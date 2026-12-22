# Capstone Nexus — Security Remediation Plan

**Date:** 2026-12-22

## Prioritized Execution Plan

### Phase 1: Authentication, MFA & Session Hardening
1. **Fail-Closed Session Check (`includes/auth.php`)**: Change `Auth::check()` catch block to return `false` on database error.
2. **Centralized Rate Limiting (`includes/auth.php`, `verify_login.php`, `forgot_password.php`)**: Replace `$_SESSION[$throttleKey]` with `RateLimiter::check()`, `RateLimiter::hit()`, and `RateLimiter::clear()` keyed by IP + email/scope.
3. **Password Policy & Rehash (`includes/auth.php`, `includes/validation.php`, `reset_password.php`, `register.php`)**: Add `password_needs_rehash()` upgrade on login and `Validator::passwordStrength()` (min 8 chars, max 72 chars, uppercase, lowercase, digit, special char).
4. **TOTP MFA (`includes/totp.php`, `database/migrations/2026_12_22_mfa_totp.sql`, `verify_login.php`, `admin/mfa.php`)**: Implement RFC 6238 TOTP, AES-256-GCM encryption at rest using `APP_ENCRYPTION_KEY`, hashed single-use recovery codes, and enrollment/verification/reset workflows.

### Phase 2: Database & Audit Log Integrity
5. **Safe User Deletion & Session Revocation (`admin/users.php`)**: Remove `UPDATE users SET id = id - 1 WHERE id > :id`. Implement safe soft-deletion (`status = 'inactive'`) when linked records exist, and add an Admin "Revoke Sessions" action (`session_version = session_version + 1`).
6. **Append-Only Audit Logs (`admin/audit_logs.php`)**: Remove `clear_logs` POST handler and UI button.

### Phase 3: Authorization, API & Proxy Hardening
7. **Project-Level IDOR Fix (`api/project_status.php`)**: Verify user role and project/team/guide/evaluator assignment before returning project health.
8. **API Method Enforcement (`api/notifications.php`)**: Require `POST` for `mark_read` and `mark_all`.
9. **Trusted Proxy IP Extraction (`includes/functions.php`)**: Only trust `X-Forwarded-For` / `X-Real-IP` when `REMOTE_ADDR` is in `TRUSTED_PROXIES`.

### Phase 4: File Upload Security
10. **Strict MIME & Archive Validation (`student/documents.php`)**: Fail securely if `fileinfo` is unavailable; add `ZipArchive` inspection (max 100 entries, max 50MB uncompressed, max 20x compression ratio, no `..` path traversal, no executable extensions).

### Phase 5: Backup, Recovery, Documentation & Security Testing
11. **Backup & Restore Scripts (`scripts/`)**: Create `backup_db.sh`, `backup_db.ps1`, and `restore_db.sh` using `pg_dump` / `pg_restore`.
12. **Documentation**: Create `PRODUCTION_DEPLOYMENT.md`, `ENVIRONMENT_CONFIGURATION.md`, `DATABASE_BACKUP_RECOVERY.md`, `INCIDENT_RESPONSE.md`, `PRODUCTION_CHECKLIST.md`, `DATABASE_MIGRATIONS.md`, and `SECURITY_TEST_REPORT.md`.
13. **Automated Security Test Suite (`tests/security_test.php`)**: Execute all 25 `SEC-01` through `SEC-25` tests and record actual results.

