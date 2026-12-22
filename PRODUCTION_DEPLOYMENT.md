# Capstone Nexus — Production Deployment Guide

## 1. Required PHP Extensions (PHP 8.2+)
- `pdo_pgsql`, `pgsql`, `openssl`, `mbstring`, `fileinfo`, `zip`

## 2. Local Development (Windows)
1. Copy `.env.example` to `.env` and configure local PostgreSQL & SMTP credentials.
2. Apply schema and migrations:
   - `database/schema.sql`
   - `database/migrations/2026_12_19_auth_otp_and_reset.sql`
   - `database/migrations/2026_12_22_security_hardening.sql`
   - `database/migrations/2026_12_22_mfa_totp.sql`
3. Start local server: `php -S 127.0.0.1:8000`

## 3. Production Linux Server (Nginx + PHP-FPM + PostgreSQL 15+)
1. Create dedicated non-root database role (`capstone_app`) with least-privilege permissions (`SELECT, INSERT, UPDATE, DELETE` on application tables; no `SUPERUSER`).
2. Store private uploads outside web root: `/var/capstone-private/uploads` (`chown www-data:www-data`, `chmod 750`).
3. Configure `php.ini` for production: `display_errors = Off`, `log_errors = On`, `expose_php = Off`, `session.cookie_secure = 1`.
4. Terminate TLS at Nginx with HTTPS redirect, HSTS, and deny access to `.env`, `.git`, `storage/`, and `scripts/`.
5. Configure cron for `scripts/backup_db.sh`.
6. **Rollback**: Restore previous release tag and run `scripts/restore_db.sh <backup.dump>` if schema rollback is required.

