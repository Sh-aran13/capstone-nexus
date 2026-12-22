#!/usr/bin/env bash
# Capstone Nexus - Automated PostgreSQL Backup Script
set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/var/backups/capstone-nexus}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_NAME="${DB_NAME:-capstone_nexus}"
DB_USER="${DB_USER:-capstone_app}"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

OUT_FILE="${BACKUP_DIR}/capstone_${TIMESTAMP}.dump"
PGPASSWORD="${DB_PASS:-}" pg_dump -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -F c -Z 9 -f "$OUT_FILE" "$DB_NAME"
sha256sum "$OUT_FILE" > "${OUT_FILE}.sha256"
chmod 600 "$OUT_FILE" "${OUT_FILE}.sha256"

# Prune backups older than retention period
find "$BACKUP_DIR" -type f \( -name "*.dump" -o -name "*.sha256" \) -mtime +"$RETENTION_DAYS" -delete
echo "Backup completed: $OUT_FILE"

