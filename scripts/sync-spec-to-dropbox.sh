#!/usr/bin/env bash
#
# Copies docs/spec/ one way to the Dropbox folder Erik reads. DRY RUN by default: shows what would change.
# Pass --sync to actually copy.
#
# The repo is the source of truth. Files in the Dropbox copy that were changed there since the last sync are
# NOT overwritten silently: the script stops and lists them, so they can be taken over into the repo first.
# Pass --force to overwrite them anyway.
#
# Usage: scripts/sync-spec-to-dropbox.sh [--sync] [--force]

set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

SRC="docs/spec/"
DEST="$HOME/Dropbox/Woofpilot/other-business-ideas/Cask-and-Label/server-api/"
MANIFEST=".synced-from-repo.sha256"

sync=false
force=false
for arg in "$@"; do
    case "$arg" in
        --sync) sync=true ;;
        --force) force=true ;;
        *) echo "Unknown option: $arg" >&2; exit 2 ;;
    esac
done

# Refuse anything but the one expected folder (a typo must never rsync --delete elsewhere).
case "$DEST" in
    "$HOME/Dropbox/Woofpilot/other-business-ideas/Cask-and-Label/server-api/") ;;
    *) echo "Refusing unexpected destination: $DEST" >&2; exit 1 ;;
esac
[[ -d "$SRC" ]] || { echo "No $SRC in this repo." >&2; exit 1; }
[[ -d "$HOME/Dropbox/Woofpilot/other-business-ideas/Cask-and-Label" ]] || { echo "Dropbox folder not found." >&2; exit 1; }

# Files changed in Dropbox since the last sync: their checksum no longer matches the manifest.
if [[ -f "$DEST$MANIFEST" ]] && ! $force; then
    changed=$(cd "$DEST" && sha256sum --quiet -c "$MANIFEST" 2>/dev/null | sed 's/: FAILED.*//' || true)
    if [[ -n "$changed" ]]; then
        echo "These files were changed in the Dropbox copy since the last sync:" >&2
        echo "$changed" | sed 's/^/  /' >&2
        echo "Take the changes over into $SRC first, or run again with --force to overwrite them." >&2
        exit 1
    fi
fi

if ! $sync; then
    echo "Dry run (nothing copied). Would change:"
    mkdir -p "$DEST" 2>/dev/null || true
    rsync -rtci --delete --exclude "$MANIFEST" --dry-run "$SRC" "$DEST"
    echo "Run with --sync to copy."
    exit 0
fi

mkdir -p "$DEST"
rsync -rtci --delete --exclude "$MANIFEST" "$SRC" "$DEST"
(cd "$DEST" && find . -type f ! -name "$MANIFEST" -print0 | sort -z | xargs -0 -r sha256sum > "$MANIFEST")
echo "Synced $SRC → $DEST"
