#!/bin/sh
# The nightly backup on the host: the database (mysqldump) and the photo files (writable/files), in one tar, encrypted
# for backup-recipient.pem (openssl cms, AES-256). Only the holder of the private key (not on the host) can read it,
# so a copy that leaks from the host or the off-site location is useless.
#
# Kept in backups/<app>/ next to the app folder (/subsites/api.webweaver.be/backups/cask-and-label-api/: not in any
# web folder), the last 14. scripts/deploy-server.sh --fetch-backups copies them
# off the host; scripts/restore-backup.sh decrypts one and loads it into the local Docker database (practise it).
set -eu
APP="$(cd "$(dirname "$0")/.." && pwd)"
NAME="$(basename "$APP")"
DEST="$(dirname "$APP")/backups/$NAME"
CERT="$APP/backup-recipient.pem"
KEEP=14
umask 077
mkdir -p "$DEST"

# The database login from .env (lines like `database.default.password = …`).
env_value() { sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$APP/.env" | tail -n 1 | sed "s/^['\"]//; s/['\"][[:space:]]*\$//"; }
DB_HOST="$(env_value 'database\.default\.hostname')"
DB_NAME="$(env_value 'database\.default\.database')"
DB_USER="$(env_value 'database\.default\.username')"
DB_PASS="$(env_value 'database\.default\.password')"

WORK="$(mktemp -d "$DEST/.work.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

# The password through a client config file (never on the command line, where `ps` shows it).
printf '[client]\npassword=%s\n' "$DB_PASS" >"$WORK/my.cnf"
mysqldump --defaults-extra-file="$WORK/my.cnf" -h "$DB_HOST" -u "$DB_USER" \
  --single-transaction --quick --routines --no-tablespaces --default-character-set=utf8mb4 "$DB_NAME" >"$WORK/database.sql"
rm -f "$WORK/my.cnf"

tar -C "$WORK" -cf "$WORK/backup.tar" database.sql
if [ -d "$APP/writable/files" ]; then
  tar -C "$APP/writable" -rf "$WORK/backup.tar" files
fi
openssl cms -encrypt -binary -aes256 -stream -outform DER -in "$WORK/backup.tar" -out "$DEST/$NAME-$STAMP.tar.cms" "$CERT"

# Keep the newest $KEEP.
ls -1 "$DEST"/"$NAME"-*.tar.cms 2>/dev/null | sort | head -n -"$KEEP" | while read -r old; do rm -f "$old"; done
echo "$(date -u +%FT%TZ) backup $NAME-$STAMP.tar.cms ($(wc -c <"$DEST/$NAME-$STAMP.tar.cms") bytes)"
