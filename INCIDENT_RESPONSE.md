# Capstone Nexus — Incident Response Plan

1. **Detection**: Monitor `audit_logs`, PHP error logs, and `/api/health.php`.
2. **Containment**:
   - Suspend compromised accounts (`status = 'inactive'`) and increment `session_version` to revoke all active sessions immediately.
   - Rotate `APP_ENCRYPTION_KEY`, `DB_PASS`, and `SMTP_PASS` if credential exposure is suspected.
3. **Eradication & Recovery**: Patch root cause, restore from verified `pg_dump` backup if data integrity was affected.
4. **Post-Incident**: Preserve `audit_logs` (append-only) and document timeline.

