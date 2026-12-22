# Capstone Nexus — Database Backup & Recovery

## Automated Backups
- Script: `scripts/backup_db.sh` using `pg_dump -F c -Z 9` with SHA-256 checksums.
- Storage: `/var/backups/capstone-nexus` (`chmod 700`), outside the web root.
- Retention: 14 days local + encrypted off-site sync.

## Recovery Procedure
1. Verify backup checksum: `sha256sum -c <backup.dump>.sha256`
2. Restore using `scripts/restore_db.sh <backup.dump>` (`pg_restore --clean --if-exists`).
3. Verify application health via `/api/health.php`.

