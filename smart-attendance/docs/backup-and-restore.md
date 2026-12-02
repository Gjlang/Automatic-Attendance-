# Encrypted backup and restore

> **DRAFT - review with IT before go-live.**

## What must be backed up
| Item | Why | Contains biometrics? |
|---|---|---|
| MySQL database | everything: attendance, logs, encrypted face templates, users | yes (encrypted templates) |
| `storage/app/private` | registration photos, selfies, correction attachments, export files | **yes (photos)** |
| `.env` (separately, in a password manager / vault) | `APP_KEY` decrypts templates and 2FA secrets; without it the database backup is useless | key material |

**Biometric data in backups needs the same protection and the same retention as the live data.** Backups older than the
selfie retention period still contain selfies, so keep backups no longer than needed (suggested: 30 days) and never
copy them to personal devices or unencrypted cloud storage.

## How (scripts/backup.sh)
1. `mysqldump --single-transaction` of the database, compressed.
2. `tar` of `storage/app/private`, compressed.
3. Both encrypted with [age](https://age-encryption.org) to a **public key**; the private key is kept offline by two
   named people. A stolen backup file is unreadable.
4. Copied to off-site storage (separate account, versioning on, delete protection), then local copies removed.
5. Old backups rotated (`BACKUP_KEEP_DAYS`).

Cron (daily 01:30, before the 02:30 purge):

```
30 1 * * * cd /var/www/attendance && BACKUP_AGE_RECIPIENT=age1... ./scripts/backup.sh >> storage/logs/backup.log 2>&1
```

## Restore test (scripts/restore-test.sh) - monthly, and before go-live
1. Decrypt the latest backup with the private key on an isolated machine.
2. Load it into a **separate** empty database and storage folder (never production).
3. Run migrations status and a few checks (user count, latest attendance date, a photo file opens, a template decrypts
   with the production `APP_KEY`).
4. Write the result (date, backup file, duration, who) in the go-live checklist; destroy the test copy afterwards.

## Disaster recovery
- Target: restore within _4_ hours, lose at most _24_ hours of data (daily backup). For less data loss, add MySQL binlog
  shipping.
- After a restore: run `php artisan attendance:close-day --date=...` for the missing days and check the review queue.
