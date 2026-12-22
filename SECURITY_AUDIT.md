# Capstone Nexus — Security Audit Report

**Audit Date:** 2026-12-22  
**Scope:** Full-stack PHP 8.2+ / PostgreSQL 15+ application (`admin/`, `coordinator/`, `faculty/`, `student/`, `evaluator/`, `api/`, `includes/`, `config/`)

## Summary of Findings

| ID | Severity | Finding | Affected File(s) / Table(s) | Status / Remediation |
|---|---|---|---|---|
| AUD-01 | **Critical** | User deletion renumbers primary keys (`UPDATE users SET id = id - 1 WHERE id > :id`), breaking referential integrity and corrupting foreign-key / audit references | `admin/users.php` (`users` table) | **Open** — Remove PK renumbering; use safe soft-deletion (`status = 'inactive'` / `deleted_at`) or controlled deletion with FK integrity |
| AUD-02 | **High** | `Auth::attempt()` and `Auth::verifyCredentials()` still use session-only `$_SESSION[$throttleKey]` rate limiting instead of PostgreSQL-backed `RateLimiter`, allowing bypass by clearing cookies | `includes/auth.php`, `rate_limits` table | **Open** — Wire `RateLimiter::check()` / `RateLimiter::hit()` / `RateLimiter::clear()` into `Auth`, OTP, password reset, and API endpoints |
| AUD-03 | **High** | `Auth::check()` fails open (`return true;`) when a database exception occurs during `session_version` verification | `includes/auth.php` (`Auth::check()`) | **Open** — Fail closed (`return false;`) on database error |
| AUD-04 | **High** | `api/project_status.php` lacks project-level authorization (IDOR); any authenticated user can query any `project_id` | `api/project_status.php` (`projects` table) | **Open** — Enforce role and project-membership/assignment authorization |
| AUD-05 | **High** | Unrestricted `clear_logs` action in `admin/audit_logs.php` deletes all rows from `audit_logs`, violating append-only audit trail | `admin/audit_logs.php` (`audit_logs` table) | **Open** — Remove `clear_logs` handler and UI button; keep `audit_logs` append-only |
| AUD-06 | **High** | No TOTP-based Multi-Factor Authentication (MFA) for Admin and privileged roles; Email OTP is the only second factor | `includes/auth.php`, `verify_login.php`, `users` table | **Open** — Implement TOTP MFA (`includes/totp.php`), encrypted secrets at rest, hashed single-use recovery codes, and enrollment/verification/reset flows |
| AUD-07 | **High** | `Functions::getClientIp()` blindly trusts `HTTP_CLIENT_IP`, `HTTP_X_FORWARDED_FOR`, and `HTTP_X_REAL_IP`, enabling IP spoofing to bypass rate limits and forge audit logs | `includes/functions.php` (`getClientIp()`) | **Open** — Only trust forwarded headers when `REMOTE_ADDR` matches configured `TRUSTED_PROXIES` |
| AUD-08 | **Medium** | `student/documents.php` falls back to client-supplied `$_FILES['type']` when `finfo_open` is unavailable, and lacks ZIP archive safety validation (entry count, uncompressed size, path traversal, executables) | `student/documents.php` | **Open** — Fail securely if `fileinfo` is unavailable; add `ZipArchive` inspection for `.zip` uploads |
| AUD-09 | **Medium** | `Auth::attempt()` and `Auth::verifyCredentials()` do not call `password_needs_rehash()` on login; `Validator` lacks centralized password complexity helper | `includes/auth.php`, `includes/validation.php` | **Open** — Add `password_needs_rehash()` upgrade on login and `Validator::passwordStrength()` |
| AUD-10 | **Medium** | `api/notifications.php` `mark_read` / `mark_all` actions do not enforce `POST` method before `Csrf::enforce()` | `api/notifications.php` | **Open** — Enforce `$_SERVER['REQUEST_METHOD'] === 'POST'` for state-changing API actions |
| AUD-11 | **Medium** | `Auth::attempt()` does not set `session_version`, `login_at`, or `last_activity` in `$_SESSION` | `includes/auth.php` | **Open** — Set `session_version`, `login_at`, and `last_activity` consistently |
| AUD-12 | **Low** | Missing automated PostgreSQL backup/restore scripts and production deployment/incident-response documentation | `scripts/`, docs | **Open** — Add `scripts/backup_db.ps1`, `scripts/backup_db.sh`, `scripts/restore_db.sh`, and operational docs |

## Previously Remediated Controls (Verified in Codebase)
- `logout.php`: Enforces `POST`-only with `Csrf::enforce()` (SEC-12).
- `verify_login.php`: Uses atomic `UPDATE login_otp_challenges SET used_at = CURRENT_TIMESTAMP ... RETURNING id` inside a transaction (SEC-09).
- `reset_password.php`: Uses SHA-256 token hashing, 15-minute expiry, single-use consumption, `session_version` increment, and `no-store` / `no-referrer` headers (SEC-10).
- `includes/security_headers.php`: Sets `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy: frame-ancestors 'self';`, `Strict-Transport-Security` (on HTTPS), and `Cache-Control: no-store` for authenticated sessions.
- `api/health.php`: Returns minimal `{"status":"ok"}` without exposing sensitive details.
