#!/usr/bin/env bash
# Restore test: decrypts a backup into a SEPARATE database and folder and checks it is usable.
# Never point this at production. Run on an isolated machine that has the age private key.
#   AGE_KEY=~/backup-key.txt RESTORE_DB=attendance_restore_test ./scripts/restore-test.sh storage/backups/db-....sql.gz.age storage/backups/private-....tar.gz.age
set -euo pipefail

DB_BACKUP="${1:?db backup file}"; FILES_BACKUP="${2:?private files backup file}"
: "${AGE_KEY:?Set AGE_KEY to the age private key file}"
RESTORE_DB="${RESTORE_DB:-attendance_restore_test}"
RESTORE_DIR="$(mktemp -d)"
trap 'rm -rf "$RESTORE_DIR"' EXIT

case "$RESTORE_DB" in *restore*|*test*) ;; *) echo "RESTORE_DB must contain 'restore' or 'test' (safety)"; exit 1;; esac

start=$(date +%s)
mysql -e "DROP DATABASE IF EXISTS \`$RESTORE_DB\`; CREATE DATABASE \`$RESTORE_DB\`;"
age -d -i "$AGE_KEY" "$DB_BACKUP" | gunzip | mysql "$RESTORE_DB"
age -d -i "$AGE_KEY" "$FILES_BACKUP" | tar -C "$RESTORE_DIR" -xzf -

users=$(mysql -N -e "SELECT COUNT(*) FROM \`$RESTORE_DB\`.users")
last_day=$(mysql -N -e "SELECT MAX(work_date) FROM \`$RESTORE_DB\`.attendance_days")
photos=$(find "$RESTORE_DIR/private/face" -type f 2>/dev/null | wc -l)

echo "Restore test $(date -Is)"
echo "  users:            $users"
echo "  latest work date: $last_day"
echo "  photo files:      $photos"
echo "  duration:         $(( $(date +%s) - start )) s"
echo "Check one template decrypts: point a copy of the app (with the production APP_KEY) at $RESTORE_DB and run"
echo "  php artisan tinker --execute='echo count(App\\Models\\FaceProfile::whereNull(\"deleted_at\")->first()?->embedding_encrypted ?? []);'"
echo "Then: mysql -e 'DROP DATABASE \`$RESTORE_DB\`'   (the extracted files are removed automatically)"
