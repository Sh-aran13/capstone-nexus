# Capstone Nexus — Database Migrations

1. `database/schema.sql` — Base schema (users, roles, projects, teams, documents, evaluations, audit_logs, etc.)
2. `database/migrations/2026_12_19_auth_otp_and_reset.sql` — `login_otp_challenges`, `password_reset_tokens`
3. `database/migrations/2026_12_22_security_hardening.sql` — `users.session_version`, `rate_limits` table
4. `database/migrations/2026_12_22_mfa_totp.sql` — `users.mfa_enabled`, `users.mfa_secret_enc`, `mfa_recovery_codes` table (applied & verified on PostgreSQL 18.1)

