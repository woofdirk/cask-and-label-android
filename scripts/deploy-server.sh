#!/usr/bin/env bash
#
# Build the production server package and upload it to the FTP host. By default this is a DRY
# RUN: it builds everything and shows exactly which files would be uploaded or deleted, without
# touching the server. Pass --upload to actually deploy.
#
# The FTP password is read from the desktop keyring (never from this repo, a command-line
# argument, or the output). Host/user/remote dir come from server/_prd/ftp.conf (gitignored).
#
# Same flow as WoofPilot's scripts/deploy-server.sh, for this app's own instance on the host.
#
# What gets deployed:
#   app/, vendor/  mirrored exactly — remote files that no longer exist locally are DELETED
#   public/        uploaded, but nothing remote is ever deleted (host may add files there)
#   spark, preload.php, composer.json, composer.lock
# Never touched: .env (copied with scp — plain FTP would send its secrets unencrypted) and
# writable/ (runtime logs, cache, and the photo files of FileStore live there).
#
# One-time setup:
#   1. Create server/_prd/ftp.conf:
#        FTP_HOST="ftp.example.com"
#        FTP_USER="your-ftp-user"
#        FTP_REMOTE_DIR="/"          # folder that contains app/, public/, vendor/ on the server
#   2. Store the password in the keyring (prompts for it, never echoed):
#        secret-tool store --label="Cask & Label API FTP" service cask-and-label-api-ftp user "your-ftp-user"
#
# Usage:
#   scripts/deploy-server.sh [options]
#
# Options:
#   --all        The whole release: dry run → asks "Upload?" → upload → migrate → --check (which
#                also confirms the server now reports the build just uploaded) → --audit. Stops at
#                the first step that fails. Asks for the migrate token up front if it needs it.
#                Exit code 3: deployed fine, but the audit found a known vulnerability.
#   --upload     Actually upload (default is a dry run).
#   --migrate    Run the pending database migrations (POST /v1/system/migrate: the core's and the app's). Asks for
#                SYSTEM_MIGRATE_TOKEN once per desktop login: it is kept only in memory-backed
#                $XDG_RUNTIME_DIR (gone at logout or reboot, readable only by you), never on disk
#                or on a command line. A rejected token is forgotten, so the next run asks again.
#   --check      Ask the live API whether it answers without a server error (5xx) — every
#                request reads the host's .env, so a broken .env shows up here — and show the
#                deployed build. No FTP needed.
#   --audit      Check the PHP packages in composer.lock (production ones, as deployed) against the
#                published security advisories (`composer audit`, in Docker). Fails when one is
#                affected: update it (composer update <package>), test, deploy. Run last in --all,
#                after the deploy is live, so it never slows a release down.
#   --check-ftp  Only test the FTP login and show the remote folder, then exit.
#   --logs       Download today's server log (writable/logs/) into server/_prd/logs/ (gitignored)
#                and show its last lines — for diagnosing production errors, which CodeIgniter
#                hides from HTTP responses. Plain FTP, like the deploy itself.
#   -h, --help   Show this help.
#
# The API address is https://cask-and-label-api.webweaver.be, unless API_URL is set in ftp.conf or in the
# environment (e.g. API_URL=http://localhost:8091 for the Docker server).
#
# Examples:
#   scripts/deploy-server.sh            # build + show what would change
#   scripts/deploy-server.sh --all      # release: dry run, upload, migrate, check
#   scripts/deploy-server.sh --check    # is the live API healthy?
#   scripts/deploy-server.sh --audit    # known vulnerabilities in our PHP packages?

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

CONF="${CASK_FTP_CONF:-server/_prd/ftp.conf}"
KEYRING_SERVICE="cask-and-label-api-ftp"
MODE="dry-run"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --all) MODE="all" ;;
        --upload) MODE="upload" ;;
        --migrate) MODE="migrate" ;;
        --check) MODE="check" ;;
        --check-ftp) MODE="check-ftp" ;;
        --logs) MODE="logs" ;;
        --audit) MODE="audit" ;;
        -h|--help)
            # The comment block at the top of this file.
            awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "${BASH_SOURCE[0]}"
            exit 0
            ;;
        *)
            echo "Unknown option: $1" >&2
            exit 1
            ;;
    esac
    shift
done

ENV_API_URL="${API_URL:-}"
API_URL="https://cask-and-label-api.webweaver.be"
if [[ -f "$CONF" ]]; then
    # shellcheck source=/dev/null
    source "$CONF"
fi
API_URL="${ENV_API_URL:-$API_URL}"
API_URL="${API_URL%/}"

# Fails (returns 1) when the live API answers with a server error or not at all. $1, optional:
# the build stamp the server should report (after an upload).
check_api() {
    local expect="${1:-}" body status ok=0
    body="$(mktemp)"
    echo "==> Checking $API_URL..."
    for path in /v1/version; do
        status="$(curl -s -o "$body" -w '%{http_code}' --max-time 20 "$API_URL$path" || true)"
        if [[ "$status" == "000" || "$status" -ge 500 ]]; then
            echo "    FAIL $path → HTTP $status" >&2
            head -c 400 "$body" >&2; echo >&2
            ok=1
        else
            echo "    ok   $path → HTTP $status"
        fi
    done
    if (( ok == 0 )); then
        local build
        build="$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d.get("build","?"))' "$body" 2>/dev/null || echo "?")"
        python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print("    server %s, build %s, deployed %s" % (d.get("server"), d.get("build"), d.get("deployedAt")))' "$body" 2>/dev/null \
            || { echo "    FAIL /v1/version did not answer JSON" >&2; ok=1; }
        if [[ -n "$expect" && "$build" != "$expect" ]]; then
            echo "    FAIL the server reports build $build, expected $expect" >&2
            ok=1
        fi
    fi
    rm -f "$body"
    if (( ok != 0 )); then
        echo "==> The API is NOT healthy. Look at: scripts/deploy-server.sh --logs (an unreadable .env" >&2
        echo "    logs nothing — check it in the host's file manager)." >&2
        return 1
    fi
    echo "==> The API answers without server errors."
}

TOKEN_CACHE=""
if [[ -n "${XDG_RUNTIME_DIR:-}" && -d "$XDG_RUNTIME_DIR" ]]; then
    # One per server, so a local test token is never sent to production.
    TOKEN_CACHE="$XDG_RUNTIME_DIR/cask-and-label-migrate-token-$(sed -E 's|^[a-z]+://||; s|[^A-Za-z0-9.-]+|_|g' <<<"$API_URL")"
fi
MIGRATE_TOKEN=""

# Reads SYSTEM_MIGRATE_TOKEN from this login's cache, or asks for it (not echoed) and caches it.
load_migrate_token() {
    if [[ -n "$MIGRATE_TOKEN" ]]; then return 0; fi
    if [[ -n "$TOKEN_CACHE" && -s "$TOKEN_CACHE" ]]; then
        MIGRATE_TOKEN="$(cat "$TOKEN_CACHE")"
        return 0
    fi
    read -r -s -p "SYSTEM_MIGRATE_TOKEN (asked once per login): " MIGRATE_TOKEN; echo
    if [[ -z "$MIGRATE_TOKEN" ]]; then
        echo "ERROR: no token given." >&2
        return 1
    fi
    if [[ -n "$TOKEN_CACHE" ]]; then
        (umask 077; printf '%s' "$MIGRATE_TOKEN" > "$TOKEN_CACHE")
    fi
}

run_migrate() {
    local body status
    load_migrate_token || return 1
    body="$(mktemp)"
    echo "==> Running the migrations on $API_URL..."
    # The header comes in on stdin, so the token never appears on a command line (ps).
    status="$(printf 'X-Migrate-Secret: %s\n' "$MIGRATE_TOKEN" \
        | curl -s -o "$body" -w '%{http_code}' --max-time 120 -X POST -H @- "$API_URL/v1/system/migrate" || true)"
    echo "    HTTP $status: $(head -c 400 "$body")"
    rm -f "$body"
    if [[ "$status" == "401" ]]; then
        [[ -n "$TOKEN_CACHE" ]] && rm -f "$TOKEN_CACHE"
        echo "ERROR: the token was rejected — forgotten; the next run asks again." >&2
        return 1
    fi
    if [[ "$status" != "200" ]]; then
        echo "ERROR: the migrations did not run cleanly (scripts/deploy-server.sh --logs)." >&2
        return 1
    fi
}

if [[ "$MODE" == "check" ]]; then
    check_api
    exit $?
fi
if [[ "$MODE" == "migrate" ]]; then
    run_migrate
    exit $?
fi

# Known vulnerabilities in the production PHP packages of the composer.lock in $1 (default:
# server/). Returns 1 when one is affected, 2 when the audit couldn't run (Docker, network).
run_audit() {
    local dir="${1:-$PWD/server}" status=0
    echo "==> Checking the PHP packages against published security advisories..."
    mkdir -p "$HOME/.cache/cask-and-label-composer"
    docker run --rm -u "$(id -u):$(id -g)" -v "$dir":/app -w /app \
        -v "$HOME/.cache/cask-and-label-composer":/tmp/cache -e COMPOSER_CACHE_DIR=/tmp/cache \
        composer:latest audit --locked --no-dev --abandoned=report --no-interaction || status=$?
    case "$status" in
        0) echo "==> No known vulnerabilities in the deployed packages." ;;
        1) echo "==> A package above has a known vulnerability: update it (composer update <package>), run the tests, deploy." >&2 ;;
        *) echo "==> The audit couldn't run (exit $status) — Docker or the network; try again with --audit." >&2; status=2 ;;
    esac
    return "$status"
}

if [[ "$MODE" == "audit" ]]; then
    run_audit
    exit $?
fi
if [[ "$MODE" == "all" ]]; then
    # Ask now rather than halfway through, after the upload.
    load_migrate_token
fi

for tool in lftp secret-tool docker; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "ERROR: '$tool' not found (sudo apt install lftp libsecret-tools; docker for composer)." >&2
        exit 1
    fi
done

if [[ ! -f "$CONF" ]]; then
    echo "ERROR: $CONF not found — see the setup notes in scripts/deploy-server.sh --help." >&2
    exit 1
fi
FTP_HOST="${FTP_HOST:-}" FTP_USER="${FTP_USER:-}" FTP_REMOTE_DIR="${FTP_REMOTE_DIR:-/}"
if [[ -z "$FTP_HOST" || -z "$FTP_USER" ]]; then
    echo "ERROR: FTP_HOST and FTP_USER must be set in $CONF." >&2
    exit 1
fi

# Only ever held in this variable and handed to lftp through its environment — never on a
# command line (visible in `ps`) and never printed.
if ! FTP_PASSWORD="$(secret-tool lookup service "$KEYRING_SERVICE" user "$FTP_USER" 2>/dev/null)" \
    || [[ -z "$FTP_PASSWORD" ]]; then
    echo "ERROR: no keyring entry for $FTP_USER (or the keyring is locked). Store it with:" >&2
    echo "  secret-tool store --label=\"Cask & Label API FTP\" service $KEYRING_SERVICE user \"$FTP_USER\"" >&2
    exit 1
fi

run_lftp() {
    # $1 = lftp commands to run after connecting and cd'ing to the remote dir.
    LFTP_PASSWORD="$FTP_PASSWORD" lftp -c "
        set cmd:fail-exit yes
        set ftp:list-options -a
        # Upload to a temp name and rename over the old file, so a live file is never missing
        # or half-written while PHP may be reading it.
        set xfer:use-temp-file yes
        set net:timeout 20
        set net:max-retries 2
        set net:reconnect-interval-base 5
        open --env-password -u \"$FTP_USER\" \"ftp://$FTP_HOST\"
        cd \"$FTP_REMOTE_DIR\"
        $1
    "
}

if [[ "$MODE" == "check-ftp" ]]; then
    echo "==> Logging in to $FTP_HOST as $FTP_USER, listing $FTP_REMOTE_DIR..."
    run_lftp "cls -1 --sort=name"
    exit 0
fi

if [[ "$MODE" == "logs" ]]; then
    LOG_NAME="log-$(date +%Y-%m-%d).log"
    mkdir -p server/_prd/logs
    echo "==> Downloading writable/logs/$LOG_NAME from $FTP_HOST..."
    if ! run_lftp "get writable/logs/$LOG_NAME -o \"server/_prd/logs/$LOG_NAME\"" >/dev/null 2>&1; then
        echo "No log for today on the server (nothing logged yet, or writable/logs/ isn't there)." >&2
        exit 1
    fi
    echo "==> Saved to server/_prd/logs/$LOG_NAME — last 40 lines:"
    tail -n 40 "server/_prd/logs/$LOG_NAME"
    exit 0
fi

# Guard: the remote dir must already look like this project, so a wrong FTP_REMOTE_DIR can't
# end up mirroring (and deleting) inside some other folder.
echo "==> Checking $FTP_HOST:$FTP_REMOTE_DIR looks like the Cask & Label API..."
if ! run_lftp "cls -1 public/index.php" >/dev/null 2>&1; then
    echo "ERROR: $FTP_REMOTE_DIR on $FTP_HOST has no public/index.php — wrong FTP_REMOTE_DIR in" >&2
    echo "$CONF, or the login failed. Try: scripts/deploy-server.sh --check-ftp" >&2
    exit 1
fi

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

echo "==> Staging a clean copy of the server in $STAGE..."
cp -a server/app server/public server/spark server/preload.php \
    server/composer.json server/composer.lock "$STAGE/"
rm -f "$STAGE/app/BUILD"

# Stamp what's being deployed (WebweaverCore::buildStamp): GET /v1/version reports it.
BUILD_COMMIT="$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
if [[ -n "$(git status --porcelain -- server 2>/dev/null)" ]]; then
    BUILD_COMMIT="$BUILD_COMMIT+dirty"
fi
echo "$BUILD_COMMIT $(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STAGE/app/BUILD"
echo "==> Build stamp: $(cat "$STAGE/app/BUILD")"

echo "==> Building production vendor/ (no dev packages)..."
# The composer image lacks ext-intl; that's fine for building vendor/. The core comes from
# its public GitHub repository, at the commit in composer.lock.
mkdir -p "$HOME/.cache/cask-and-label-composer"
docker run --rm -u "$(id -u):$(id -g)" \
    -v "$STAGE":/work -w /work \
    -v "$HOME/.cache/cask-and-label-composer":/tmp/cache -e COMPOSER_CACHE_DIR=/tmp/cache \
    composer:latest install --no-dev --optimize-autoloader --no-interaction --no-progress \
    --ignore-platform-req=ext-intl

if [[ -d "$STAGE/vendor/phpunit" ]]; then
    echo "ERROR: dev dependencies ended up in vendor/ — refusing to deploy." >&2
    exit 1
fi
if [[ ! -f "$STAGE/vendor/autoload.php" || ! -f "$STAGE/public/index.php" ]]; then
    echo "ERROR: staged package is incomplete (missing vendor/autoload.php or public/index.php)." >&2
    exit 1
fi

MIRROR="mirror --reverse --overwrite --no-perms --no-umask --parallel=4"
MIRROR_CMDS="
    $MIRROR --delete \"$STAGE/app\" app
    $MIRROR --delete \"$STAGE/vendor\" vendor
    $MIRROR \"$STAGE/public\" public
"
TOP_FILES=(spark preload.php composer.json composer.lock)

show_plan() {
    echo "==> DRY RUN against $FTP_HOST:$FTP_REMOTE_DIR — nothing will be changed."
    local plan="$STAGE/plan.txt"
    run_lftp "$(sed 's/mirror /mirror --dry-run /' <<<"$MIRROR_CMDS")" >"$plan"
    # lftp prints the raw commands it would run: "get ... file:<local path>" per upload and
    # "rm ftp://<remote path>" per deletion. Turn those into readable relative paths.
    mapfile -t UPLOADS < <(sed -n "s|^get .* file:$STAGE/||p" "$plan")
    mapfile -t DELETES < <(grep '^rm ' "$plan" | sed -E 's|^rm ftp://[^/]*/||; s|%2F|/|g')
    echo "--- Would upload ${#UPLOADS[@]} changed file(s) + ${TOP_FILES[*]}:"
    (( ${#UPLOADS[@]} > 0 )) && printf '    %s\n' "${UPLOADS[@]:0:40}"
    if (( ${#UPLOADS[@]} > 40 )); then
        echo "    ... and $(( ${#UPLOADS[@]} - 40 )) more"
    fi
    echo "--- Would DELETE ${#DELETES[@]} remote file(s):"
    if (( ${#DELETES[@]} > 0 )); then
        printf '    %s\n' "${DELETES[@]}"
    fi
}

upload() {
    echo "==> Uploading to $FTP_HOST:$FTP_REMOTE_DIR..."
    local put_cmds=""
    for f in "${TOP_FILES[@]}"; do
        put_cmds+="put \"$STAGE/$f\" -o \"$f\"
"
    done
    run_lftp "$(sed 's/mirror /mirror --verbose=1 /' <<<"$MIRROR_CMDS")
$put_cmds"
}

case "$MODE" in
    dry-run)
        show_plan
        echo "==> Dry run done. Re-run with --upload (or --all) to deploy these changes."
        ;;
    upload)
        upload
        echo "==> Deployed. If this release adds migrations, run: scripts/deploy-server.sh --migrate"
        ;;
    all)
        show_plan
        read -r -p "Upload these changes? [y/N] " answer
        if [[ "$answer" != [yY]* ]]; then
            echo "==> Stopped before uploading; nothing changed."
            exit 1
        fi
        upload
        echo "==> Uploaded."
        run_migrate
        check_api "$BUILD_COMMIT"
        echo "==> Release done: build $BUILD_COMMIT is live, migrated and answering."
        # Last, so it never holds up a release; checks the lock file exactly as deployed.
        if ! run_audit "$STAGE"; then
            echo "==> The deploy itself succeeded; see the audit above." >&2
            exit 3
        fi
        ;;
esac
