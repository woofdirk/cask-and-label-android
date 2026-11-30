#!/usr/bin/env bash
#
# Makes the key pair of the encrypted backups (server/bin/backup.sh), once. The public certificate goes into the repo
# (server/backup-recipient.pem) and is deployed; the PRIVATE key stays on this machine, and belongs in the password
# manager too: without it no backup can ever be read. It refuses to overwrite either file.
#
# Usage: scripts/backup-keys.sh [private key path, default ~/.config/webweaver/backup-keys/cask-and-label.key]
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
KEY="${1:-$HOME/.config/webweaver/backup-keys/cask-and-label.key}"
CERT="server/backup-recipient.pem"
if [[ -e "$KEY" || -e "$CERT" ]]; then
    echo "ERROR: $KEY or $CERT exists already; not overwriting (old backups need the old key)." >&2
    exit 1
fi
mkdir -p "$(dirname "$KEY")"
chmod 700 "$(dirname "$KEY")"
(umask 077; openssl req -x509 -newkey rsa:4096 -nodes -sha256 -days 36500 -subj "/CN=Cask & Label API backups" \
    -keyout "$KEY" -out "$CERT" 2>/dev/null)
echo "Private key: $KEY (mode 600). Put a copy in the password manager now."
echo "Certificate: $CERT (commit it; deployed with the server)."
