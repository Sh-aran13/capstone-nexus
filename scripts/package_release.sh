#!/usr/bin/env bash
# Capstone Nexus - Secure Release Packaging Script
set -euo pipefail

RELEASE_NAME="${1:-capstone-nexus-release-$(date +%Y%m%d_%H%M%S).zip}"
STAGING_DIR="$(mktemp -d)"
trap 'rm -rf "$STAGING_DIR"' EXIT

# Copy project excluding sensitive files, git metadata, logs, and student uploads
rsync -a \
  --exclude='.git/' \
  --exclude='.env' \
  --exclude='.env.local' \
  --exclude='.env.*.local' \
  --exclude='storage/mail_log.txt' \
  --exclude='storage/protected-uploads/*' \
  --exclude='storage/logs/*' \
  --exclude='*.dump' \
  --exclude='*.sql.gz' \
  --exclude='*.log' \
  --exclude='tmp/' \
  ./ "$STAGING_DIR/"

# Verify no sensitive artifacts leaked into staging
for forbidden in ".env" ".git" "storage/mail_log.txt"; do
  if [ -e "$STAGING_DIR/$forbidden" ]; then
    echo "ERROR: Forbidden sensitive file detected in release staging: $forbidden" >&2
    exit 1
  fi
done

if find "$STAGING_DIR/storage/protected-uploads" -mindepth 1 ! -name '.gitkeep' | grep -q .; then
  echo "ERROR: Student upload files detected in release staging!" >&2
  exit 1
fi

(cd "$STAGING_DIR" && zip -qr "$OLDPWD/$RELEASE_NAME" .)
echo "Secure release archive created: $RELEASE_NAME"

