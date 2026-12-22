# Capstone Nexus — Production Readiness Checklist

- [x] PostgreSQL-backed centralized rate limiting (`includes/rate_limiter.php`, `includes/auth.php`)
- [x] Fail-closed `Auth::check()` with `session_version` revocation (`includes/auth.php`)
- [x] TOTP MFA helper & recovery codes (`includes/totp.php`, `mfa_recovery_codes` table)
- [x] Primary-key preservation on user deletion (`admin/users.php`)
- [x] Append-only audit logs in admin UI (`admin/audit_logs.php`)
- [x] Project-level IDOR protection (`api/project_status.php`)
- [x] Trusted-proxy-only IP extraction (`includes/functions.php`)
- [x] Strict `fileinfo` & `ZipArchive` upload validation (`student/documents.php`)
- [x] Automated PostgreSQL backup/restore scripts (`scripts/backup_db.sh`, `scripts/restore_db.sh`)
- [ ] Enable PHP `fileinfo` and `zip` extensions in production `php.ini`
- [ ] Run OWASP ZAP automated scan against staging HTTPS endpoint

