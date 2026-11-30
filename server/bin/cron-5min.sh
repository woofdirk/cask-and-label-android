#!/bin/sh
# Every 5 minutes (Combell scheduled task, made by scripts/setup-host.py): account deletions in the background
# (webweaver-api-core: what the request didn't finish in 2 s, then the "deleted" mail; an alert for a job late > 24 h).
# Output goes to writable/logs/cron.log.
APP="$(cd "$(dirname "$0")/.." && pwd)"
PHP="${PHP_BIN:-php}"
LOG="$APP/writable/logs/cron.log"
# One run at a time. The host has no flock: mkdir is atomic, so the lock is a folder. A lock older than
# 2 hours is from a run that died, and is taken over.
LOCK="$APP/writable/cron-5min.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
    if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +120 2>/dev/null)" ]; then
        rm -rf "$LOCK" && mkdir "$LOCK" || exit 0
    else
        exit 0
    fi
fi
trap 'rmdir "$LOCK" 2>/dev/null' EXIT
echo "$(date -u +%FT%TZ) 5min start" >>"$LOG"
"$PHP" "$APP/spark" webweaver:deletions >>"$LOG" 2>&1
echo "$(date -u +%FT%TZ) 5min end ($?)" >>"$LOG"
