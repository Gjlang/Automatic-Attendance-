#!/usr/bin/env bash
# Encrypted backup of the database and the private storage (photos, selfies, attachments).
# Needs: mysqldump, tar, gzip, age (https://age-encryption.org). Run from the app root.
#   BACKUP_AGE_RECIPIENT=age1... ./scripts/backup.sh
# Optional: BACKUP_DIR (default ./storage/backups), BACKUP_KEEP_DAYS (default 30), BACKUP_UPLOAD_CMD
#   e.g. BACKUP_UPLOAD_CMD='aws s3 cp --sse AES256 {} s3://company-attendance-backups/'
set -euo pipefail

: "${BACKUP_AGE_RECIPIENT:?Set BACKUP_AGE_RECIPIENT to the backup public key (age1...)}"
BACKUP_DIR="${BACKUP_DIR:-./storage/backups}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-30}"
STAMP="$(date +%Y%m%d-%H%M%S)"

# Read DB settings from .env without printing them.
env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
DB_HOST="$(env_value DB_HOST)"; DB_PORT="$(env_value DB_PORT)"; DB_DATABASE="$(env_value DB_DATABASE)"
DB_USERNAME="$(env_value DB_USERNAME)"; DB_PASSWORD="$(env_value DB_PASSWORD)"

mkdir -p "$BACKUP_DIR"
umask 077 # backup files readable by the owner only

DB_FILE="$BACKUP_DIR/db-$STAMP.sql.gz.age"
FILES_FILE="$BACKUP_DIR/private-$STAMP.tar.gz.age"

# Password via env var, never on the command line (visible in `ps`).
MYSQL_PWD="$DB_PASSWORD" mysqldump --single-transaction --routines --no-tablespaces \
  -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$DB_DATABASE" \
  | gzip | age -r "$BACKUP_AGE_RECIPIENT" -o "$DB_FILE"

tar -C storage/app -czf - private | age -r "$BACKUP_AGE_RECIPIENT" -o "$FILES_FILE"

if [ -n "${BACKUP_UPLOAD_CMD:-}" ]; then
  for f in "$DB_FILE" "$FILES_FILE"; do
    eval "${BACKUP_UPLOAD_CMD//\{\}/$f}"
  done
fi

# Rotate local copies.
find "$BACKUP_DIR" -name '*.age' -mtime +"$KEEP_DAYS" -delete

echo "$(date -Is) backup ok: $(basename "$DB_FILE") $(basename "$FILES_FILE")"
