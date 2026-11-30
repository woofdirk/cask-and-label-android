#!/usr/bin/env bash
#
# Practise a restore (plan step 3): decrypts a backup made by server/bin/backup.sh and loads it into a FRESH local
# database in the server's Docker MySQL (default cask_and_label_restore; never the dev or test database), then shows
# the row count per table. The photo files are unpacked next to the backup (…/files/).
#
# Usage: scripts/restore-backup.sh <backup.tar.cms> [private key] [database name]
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
BACKUP="$(realpath "$1")"
KEY="$(realpath "${2:-$HOME/.config/webweaver/backup-keys/cask-and-label.key}")"
DB="${3:-cask_and_label_restore}"
if [[ "$DB" == "cask_and_label" || "$DB" == "cask_and_label_test" ]]; then
    echo "ERROR: restore into a fresh database, not $DB." >&2
    exit 1
fi
OUT="${BACKUP%.tar.cms}"
mkdir -p "$OUT"
openssl cms -decrypt -binary -inform DER -in "$BACKUP" -inkey "$KEY" -out "$OUT/backup.tar"
tar -C "$OUT" -xf "$OUT/backup.tar"
rm -f "$OUT/backup.tar"
echo "==> Unpacked into $OUT ($(find "$OUT/files" -type f 2>/dev/null | wc -l) photo file(s))"

cd server
docker compose exec -T db mysql -uroot -proot_dev_password -e \
    "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;" 2>/dev/null
docker compose exec -T db mysql -uroot -proot_dev_password "$DB" <"$OUT/database.sql" 2>/dev/null
echo "==> Loaded into $DB. Rows per table:"
# Exact counts (information_schema's table_rows is only an estimate).
for table in $(docker compose exec -T db mysql -uroot -proot_dev_password -N -e \
        "SELECT table_name FROM information_schema.tables WHERE table_schema = '$DB' ORDER BY table_name;" 2>/dev/null); do
    printf "    %-20s %s\n" "$table" "$(docker compose exec -T db mysql -uroot -proot_dev_password -N "$DB" -e "SELECT COUNT(*) FROM \`$table\`;" 2>/dev/null)"
done
