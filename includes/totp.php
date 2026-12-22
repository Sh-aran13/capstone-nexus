<?php
/**
 * Capstone Nexus - TOTP Multi-Factor Authentication Helper (includes/totp.php)
 * Implements RFC 6238 TOTP, AES-256-GCM secret encryption at rest, and hashed recovery codes.
 */

declare(strict_types=1);

namespace CapstoneNexus\Security;

use CapstoneNexus\Config\Database;
use PDO;

class Totp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $length = 32): string
    {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_ALPHABET[random_int(0, 31)];
        }
        return $secret;
    }

    public static function getProvisioningUri(string $secret, string $email, string $issuer = 'Capstone Nexus'): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            rawurlencode($issuer),
            rawurlencode($email),
            $secret,
            rawurlencode($issuer)
        );
    }

    public static function getCode(string $secret, ?int $timeSlice = null): string
    {
        $timeSlice ??= (int)floor(time() / 30);
        $secretKey = self::base32Decode($secret);
        $time = pack('N*', 0) . pack('N*', $timeSlice);
        $hm = hash_hmac('sha1', $time, $secretKey, true);
        $offset = ord(substr($hm, -1)) & 0x0F;
        $hashpart = substr($hm, $offset, 4);
        $value = unpack('N', $hashpart)[1] & 0x7FFFFFFF;
        return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function verifyCode(string $secret, string $code, int $discrepancy = 1): bool
    {
        if (!preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $currentSlice = (int)floor(time() / 30);
        for ($i = -$discrepancy; $i <= $discrepancy; $i++) {
            if (hash_equals(self::getCode($secret, $currentSlice + $i), $code)) {
                return true;
            }
        }
        return false;
    }

    public static function encryptSecret(string $secret): string
    {
        $key = self::getEncryptionKey();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('Failed to encrypt MFA secret.');
        }
        return base64_encode($iv . $tag . $ciphertext);
    }

    public static function decryptSecret(string $encoded): string
    {
        $key = self::getEncryptionKey();
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('Invalid encrypted MFA secret.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Failed to decrypt MFA secret.');
        }
        return $plain;
    }

    public static function generateRecoveryCodes(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = strtoupper(bin2hex(random_bytes(4)) . '-' . bin2hex(random_bytes(4)));
        }
        return $codes;
    }

    public static function verifyAndConsumeRecoveryCode(PDO $pdo, int $userId, string $code): bool
    {
        $normalized = strtoupper(trim($code));
        $stmt = $pdo->prepare("
            SELECT id, code_hash
            FROM mfa_recovery_codes
            WHERE user_id = :uid AND used_at IS NULL
        ");
        $stmt->execute([':uid' => $userId]);
        $rows = $stmt->fetchAll();

        foreach ($rows as $row) {
            if (password_verify($normalized, (string)$row['code_hash'])) {
                $upd = $pdo->prepare("
                    UPDATE mfa_recovery_codes
                    SET used_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND used_at IS NULL
                    RETURNING id
                ");
                $upd->execute([':id' => (int)$row['id']]);
                return (bool)$upd->fetchColumn();
            }
        }
        return false;
    }

    private static function getEncryptionKey(): string
    {
        $rawKey = (string)Database::get('APP_ENCRYPTION_KEY', '');
        if ($rawKey === '') {
            $rawKey = (string)Database::get('DB_PASS', 'capstone-nexus-fallback-key');
        }
        return hash('sha256', $rawKey, true);
    }

    private static function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $binary = '';
        foreach (str_split($secret) as $char) {
            $pos = strpos(self::BASE32_ALPHABET, $char);
            if ($pos !== false) {
                $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
            }
        }
        $bytes = '';
        foreach (str_split($binary, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr(bindec($chunk));
            }
        }
        return $bytes;
    }
}

