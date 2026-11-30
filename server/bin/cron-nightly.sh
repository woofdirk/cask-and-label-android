#!/bin/sh
# Nightly at 03:00 (Combell scheduled task): the core's cleanup (delete markers after 180 days, old sign-in attempts,
# ended sessions), Cask & Label's cleanup (unused bottles of deleted accounts), then the encrypted backup.
APP="$(cd "$(dirname "$0")/.." && pwd)"
PHP="${PHP_BIN:-php}"
LOG="$APP/writable/logs/cron.log"
# One run at a time. The host has no flock: mkdir is atomic, so the lock is a folder. A lock older than
# 2 hours is from a run that died, and is taken over.
LOCK="$APP/writable/cron-nightly.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
    if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +120 2>/dev/null)" ]; then
        rm -rf "$LOCK" && mkdir "$LOCK" || exit 0
    else
        exit 0
    fi
fi
trap 'rmdir "$LOCK" 2>/dev/null' EXIT
echo "$(date -u +%FT%TZ) nightly start" >>"$LOG"
"$PHP" "$APP/spark" webweaver:cleanup >>"$LOG" 2>&1
"$PHP" "$APP/spark" cask:cleanup >>"$LOG" 2>&1
"$APP/bin/backup.sh" >>"$LOG" 2>&1
echo "$(date -u +%FT%TZ) nightly end" >>"$LOG"
