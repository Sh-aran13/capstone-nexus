#!/usr/bin/env bash
# Capstone Nexus - PostgreSQL Restore Script
set -euo pipefail

if [ "$#" -lt 1 ]; then
    echo "Usage: $0 <path-to-backup.dump>"
    exit 1
fi

DUMP_FILE="$1"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_NAME="${DB_NAME:-capstone_nexus}"
DB_USER="${DB_USER:-capstone_app}"

if [ -f "${DUMP_FILE}.sha256" ]; then
    sha256sum -c "${DUMP_FILE}.sha256"
fi

PGPASSWORD="${DB_PASS:-}" pg_restore -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" --clean --if-exists "$DUMP_FILE"
echo "Restore completed from: $DUMP_FILE"

