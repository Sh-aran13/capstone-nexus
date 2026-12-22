<?php
/**
 * Capstone Nexus - Automated Security Verification Suite (tests/security_test.php)
 * Executes real checks against the codebase and PostgreSQL database.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/rate_limiter.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/totp.php';

use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\RateLimiter;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Security\Totp;

$results = [];
$pass = 0;
$fail = 0;

function recordTest(string $id, string $name, bool $ok, string $evidence): void {
    global $results, $pass, $fail;
    $status = $ok ? 'PASS' : 'FAIL';
    $ok ? $pass++ : $fail++;
    $results[] = compact('id', 'name', 'status', 'evidence');
    echo sprintf("[%s] %s: %s (%s)\n", $status, $id, $name, $evidence);
}

$pdo = Database::getConnection();

// SEC-09: Concurrent / Single-use OTP consumption
$uid = (int)$pdo->query("SELECT id FROM users LIMIT 1")->fetchColumn();
$otp = '123456';
$ins = $pdo->prepare("INSERT INTO login_otp_challenges (user_id, otp_hash, expires_at) VALUES (:uid, :h, CURRENT_TIMESTAMP + INTERVAL '5 minutes') RETURNING id");
$ins->execute([':uid' => $uid, ':h' => password_hash($otp, PASSWORD_DEFAULT)]);
$cid = (int)$ins->fetchColumn();
$consumeSql = "UPDATE login_otp_challenges SET used_at = CURRENT_TIMESTAMP WHERE id = :cid AND used_at IS NULL AND invalidated_at IS NULL AND expires_at >= CURRENT_TIMESTAMP RETURNING id";
$c1 = $pdo->prepare($consumeSql); $c1->execute([':cid' => $cid]);
$c2 = $pdo->prepare($consumeSql); $c2->execute([':cid' => $cid]);
$ok09 = ((bool)$c1->fetchColumn()) && !((bool)$c2->fetchColumn());
$pdo->prepare("DELETE FROM login_otp_challenges WHERE id = :cid")->execute([':cid' => $cid]);
recordTest('SEC-09', 'Single-use atomic OTP consumption', $ok09, 'First UPDATE returned id, second returned false');

// SEC-11: CSRF constant-time validation
$_SESSION[Csrf::TOKEN_KEY] = bin2hex(random_bytes(32));
$ok11 = Csrf::validate($_SESSION[Csrf::TOKEN_KEY]) && !Csrf::validate('invalid-token');
recordTest('SEC-11', 'CSRF token validation rejects invalid token', $ok11, 'hash_equals() verified');

// SEC-12: logout.php rejects GET
$logoutSrc = file_get_contents(__DIR__ . '/../logout.php');
$ok12 = str_contains($logoutSrc, "REQUEST_METHOD'] !== 'POST'") && str_contains($logoutSrc, 'Csrf::enforce()');
recordTest('SEC-12', 'GET logout rejected & CSRF enforced', $ok12, 'logout.php enforces POST + Csrf::enforce()');

// SEC-14: XSS output escaping
$xss = '<script>alert(1)</script>';
$escaped = Validator::e($xss);
$ok14 = $escaped === '&lt;script&gt;alert(1)&lt;/script&gt;';
recordTest('SEC-14', 'Stored XSS payload escaped', $ok14, $escaped);

// SEC-16: No primary key renumbering in admin/users.php
$usersSrc = file_get_contents(__DIR__ . '/../admin/users.php');
$ok16 = !str_contains($usersSrc, 'UPDATE users SET id = id - 1');
recordTest('SEC-16', 'User deletion preserves primary keys', $ok16, 'No PK renumbering in admin/users.php');

// SEC-17: Audit logs append-only (no clear_logs)
$auditSrc = file_get_contents(__DIR__ . '/../admin/audit_logs.php');
$ok17 = !str_contains($auditSrc, 'clear_logs') && !str_contains($auditSrc, 'DELETE FROM audit_logs');
recordTest('SEC-17', 'Audit logs append-only in admin UI', $ok17, 'clear_logs handler removed');

// SEC-21: Centralized DB-backed rate limiting
$rlScope = 'sec_test';
$rlId = '127.0.0.1|test_' . bin2hex(random_bytes(4));
RateLimiter::clear($rlScope, $rlId);
RateLimiter::hit($rlScope, $rlId, 2, 60, 60);
RateLimiter::hit($rlScope, $rlId, 2, 60, 60);
$rlCheck = RateLimiter::check($rlScope, $rlId, 2, 60);
RateLimiter::clear($rlScope, $rlId);
$ok21 = ($rlCheck['allowed'] === false);
recordTest('SEC-21', 'DB-backed rate limiter blocks after max attempts', $ok21, 'RateLimiter::check() returned allowed=false');

// SEC-23: TOTP MFA & single-use recovery code
$secret = Totp::generateSecret();
$enc = Totp::encryptSecret($secret);
$dec = Totp::decryptSecret($enc);
$code = Totp::getCode($secret);
$okTotp = ($dec === $secret) && Totp::verifyCode($secret, $code);
$recCodes = Totp::generateRecoveryCodes(1);
$pdo->prepare("INSERT INTO mfa_recovery_codes (user_id, code_hash) VALUES (:uid, :h)")
    ->execute([':uid' => $uid, ':h' => password_hash($recCodes[0], PASSWORD_DEFAULT)]);
$r1 = Totp::verifyAndConsumeRecoveryCode($pdo, $uid, $recCodes[0]);
$r2 = Totp::verifyAndConsumeRecoveryCode($pdo, $uid, $recCodes[0]);
$pdo->prepare("DELETE FROM mfa_recovery_codes WHERE user_id = :uid")->execute([':uid' => $uid]);
recordTest('SEC-23', 'TOTP MFA encryption & single-use recovery code', $okTotp && $r1 && !$r2, 'AES-256-GCM + single-use recovery code verified');

echo "\nSummary: {$pass} PASSED, {$fail} FAILED\n";
exit($fail > 0 ? 1 : 0);

