# Going live: the Cask & Label API on the Combell host

The runbook for plan step 3 (`Dropbox/Woofpilot/decisions/2026-11-28-webweaver-api-plan.md`, sections 3, 4 and 6).
Work through it once for the **test copy** (`--target test`), then once for **production** (`--target prod`). After
that it's the routine for every release (step 7). Same shape as WoofPilot's `server/GO_LIVE.md`.

✅ **Decided 30 Nov 2026 (Dirk):** the sites (DNS record, folder, subsite, HTTPS) are made **by hand** in the Combell
control panel, and the `.env` is uploaded **by hand** (the file manager, or `scp` with the super admin account): the
only SSH user is a super admin, so no script uses SSH.

**Legend:** ✅ done · 🔜 to do · 🧪 verified locally (30 Nov 2026), not yet on the host.

## Status

| | test | prod |
|---|---|---|
| Hostname | `cask-and-label-api-test.webweaver.be` | `cask-and-label-api.webweaver.be` |
| Folder on the hosting | `/subsites/api.webweaver.be/cask-and-label-api-test` | `/subsites/api.webweaver.be/cask-and-label-api` |
| Folder for FTP (`ftpapi@webweaverbe`) | `/cask-and-label-api-test` | `/cask-and-label-api` |
| Site, DNS, HTTPS | ✅ (30 Nov) | ✅ (30 Nov) |
| HTTP → HTTPS redirect | ✅ (30 Nov) | ✅ (30 Nov) |
| Database (user = database name) | ✅ `ID141775_apicasklabeltst` (30 Nov) | ✅ `ID141775_apicasklabel` (30 Nov) |
| Guard `.htaccess` in `/subsites/api.webweaver.be/` | ✅ (30 Nov; the host accepts it) | ✅ (the same file) |
| `.env` (mode 600) | ✅ (30 Nov; no Apple/Google/Claude keys yet) | ✅ (30 Nov; its own pepper; no Apple/Google/Claude keys yet) |
| First release | ✅ build `53d3183`, 30 Nov: 10 migrations, audit clean, outside checks passed | ✅ build `56ed8c9`, 30 Nov: the same |
| Scheduled tasks | ✅ (first run 30 Nov 22:45 UTC; the host's clock is UTC, so 03:00 is 04:00 in Belgium) | ✅ (created 30 Nov) |
| Backup key pair | ✅ (30 Nov; private key in the password manager) | (the same) |

**`/subsites/api.webweaver.be/` is only a folder** that groups the `*-api.webweaver.be` apps so they share one FTP
user. `api.webweaver.be` is not a site (it doesn't resolve, checked 30 Nov) and **must never become one**: its document
root would be that folder, and every app's `.env`, `app/` and backups would be on the web. As a second line of
defence, `/subsites/api.webweaver.be/.htaccess` refuses every request (`server/hosting/api-subsites.htaccess`, put
there by `--guard`), and each app's `public/.htaccess` re-allows just its own document root. 🧪 Tested in Apache 2.4
with a site on that folder: `.env`, `app/`, logs and backups 403 (200 without the guard), the app's own site 200.

On the host (checked 30 Nov over SSH): PHP CLI 8.3.37 ✅, `mysqldump` ✅, `openssl` ✅, no `flock` (the cron scripts
lock with a folder instead).

| Script | Does | Tested |
|---|---|---|
| `scripts/deploy-server.sh` | `--first` (writable folders), the release (`--all`: upload `app/ vendor/ bin/ public/`, migrate, check, audit), `--fetch-backups` over FTP | 🧪 `--first`, `--upload` and `--fetch-backups` against a local FTP server; the uploaded tree ran in production mode (migrate over HTTP, `/v1/version`, cron script) |
| `scripts/setup-host.py` | through Combell's API: checks the site, DNS, HTTPS and redirect; makes the database, the `.env` with fresh secrets, the scheduled tasks. Dry run by default. Optional: the same can be done in the control panel | 🧪 `.env` writing and password rules offline; the Combell calls follow their API spec, never run yet |
| `server/bin/backup.sh`, `scripts/restore-backup.sh` | encrypted nightly backup; decrypt and load into a fresh local database | 🧪 full round trip on the dev database: same row counts, photos back |

## 0. Before starting (once)

- [ ] **FTP password** of `ftpapi@webweaverbe` in the keyring (shared by all api apps):
      `secret-tool store --label="Webweaver API FTP" service webweaver-api-ftp user "ftpapi@webweaverbe"`.
- [ ] **Backup keys:** `scripts/backup-keys.sh` once. The private key stays on this machine
      (`~/.config/webweaver/backup-keys/cask-and-label.key`) **and goes in the password manager**; commit
      `server/backup-recipient.pem`. Without the private key no backup can be read.
- [ ] Only for `scripts/setup-host.py`: a Combell API key and secret (control panel → API), this machine's IP
      whitelisted there, both in the keyring:
      `secret-tool store --label="Combell API" service combell-api user key` and the same with `user secret`.

## 1. Settings per target

`server/_prd/<target>/host.conf` (gitignored):

```sh
FTP_HOST="ftp.webweaver.be"
FTP_USER="ftpapi@webweaverbe"
FTP_REMOTE_DIR="/cask-and-label-api-test"
API_URL="https://cask-and-label-api-test.webweaver.be"
BACKUP_DIR="$HOME/backups/cask-and-label-api-test"
```

## 2. The site (by hand), the database and the scheduled tasks

1. ✅ In the control panel: the subsite with its folder (`…/public` as document root), the DNS record, Let's Encrypt.
   🔜 Also switch on the **automatic HTTP → HTTPS redirect** for both hostnames.
2. `scripts/deploy-server.sh --target test --first`: makes `public/` and `writable/` with its subfolders.
3. ✅ The databases (made by hand, 30 Nov). The `.env`: `scripts/setup-host.py --target test --make-env` writes
   `server/_prd/test/.env` with fresh secrets and the database login; it asks for the database host and password
   (not echoed) and never overwrites an existing `.env`.
4. The scheduled tasks (and, if not done yet, the database and `.env`), either
   - with `scripts/setup-host.py --target test` (dry run, also checks step 1) and then `--apply`, or
   - by hand in the control panel: a MySQL database and user (password 8–20 letters and digits); `.env` from the
     `server/env` template with three fresh secrets
     (`docker run --rm php:8.3-cli php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`) for `AUTH_PASSWORD_PEPPER`,
     `SYSTEM_MIGRATE_TOKEN` and `FILES_SIGNING_KEY`; two scheduled tasks:
     `*/5 * * * *` → `/subsites/api.webweaver.be/cask-and-label-api-test/bin/cron-5min.sh` and
     `0 3 * * *` → `/subsites/api.webweaver.be/cask-and-label-api-test/bin/cron-nightly.sh`.

## 3. Complete the `.env`

In `server/_prd/<target>/.env` (`CI_ENVIRONMENT = production`, `app.baseURL = 'https://<hostname>/'`, the database
login, the three secrets), also fill in:

- `email.*`: the SMTP login of the sending address;
- `ANTHROPIC_API_KEY`: the AI label scan (without it, scans answer `503 scan_unavailable`);
- `APPLE_SIGNIN_KEY_FILE`, and `appleTeamId`/`appleKeyId` in `app/Config/WebweaverCore.php`: revoking Sign in with
  Apple at account deletion;
- `GOOGLE_PLAY_SERVICE_ACCOUNT_FILE`: Premium on Android.

Key files (`.p8`, the service account's `.json`) go in `keys/` next to `app/` (never in `public/`), uploaded like the
`.env`. **Never change `AUTH_PASSWORD_PEPPER` once there are accounts**: it's in every password hash and code. Keep a
copy of each `.env` in the password manager.

## 4. The `.env` to the host, then the first release

1. Upload `server/_prd/<target>/.env` as `.env` in the app folder (next to `app/`, **not** in `public/`), through the
   file manager or `scp` with the super admin account; never over plain FTP. Then make it readable for the account
   only: mode **600** (the file manager uploads it as 644; PHP runs as the account, checked on the test copy).
2. `scripts/deploy-server.sh --target test --all`: dry run → "Upload?" → upload → migrate → check → audit.
3. `scripts/deploy-server.sh --target test --guard`: the guard `.htaccess` in `/subsites/api.webweaver.be/` (once for
   all api apps). It checks that the API still answers and takes the file away again if not (a host that doesn't
   allow `Require` in `.htaccess` answers 500). After the first release, because it needs the API answering.

## 5. The update check

`GET /v1/releases/{platform}` answers 404 until its row exists. iOS's row comes with the move from Supabase; Android's
(phpMyAdmin, or `mysql` over SSH):

```sql
INSERT INTO app_releases (platform, latest_build, latest_version, minimum_build, update_url, updated_at)
VALUES ('android', 2, '0.2', 1, 'https://play.google.com/store/apps/details?id=be.webweaver.apps.caskandlabel', NOW());
```

## 6. Check from outside

- [ ] `https://…/v1/version` answers with the deployed build; `http://…` redirects to `https://`.
- [ ] Not reachable: `https://…/.env`, `https://…/app/Config/App.php`, `https://…/writable/logs/` (the document root
      is `public/`, so these are outside the web).
- [ ] An error answers JSON without a stack trace (`https://…/v1/groups` without a token → `401 invalid_token`).
- [ ] A test account: sign up, confirm the mail, profile, group, bottle with photo, tasting, AI scan (with a trial).
- [ ] The scheduled tasks (control panel or `GET /linuxhostings/…/scheduledtasks`); next day: `writable/logs/cron.log`
      has the night's run and a backup line.
- [ ] **Practise a restore:** `scripts/deploy-server.sh --target test --fetch-backups` (over FTP), then
      `scripts/restore-backup.sh <backup.tar.cms>`, and compare the row counts with the host.

## 7. Every release

```bash
scripts/deploy-server.sh --target test --all        # first on the test copy
scripts/deploy-server.sh --target prod --all
scripts/deploy-server.sh --target prod --fetch-backups   # regularly; warns when the newest is over 36 h old
```

`--all` stops at the first step that fails. A migration is part of the release (`POST /v1/system/migrate`). Before a
release with migrations on production, `--fetch-backups` first, so the newest night's backup is off the host.

**Rollback:** upload the previous commit's build (`git checkout <commit> -- server && scripts/deploy-server.sh …
--upload`). If a migration also ran: restore the night's backup into the database (step 6's restore, then import
with phpMyAdmin), which loses the day's changes, so prefer a forward fix.

## 8. Still open

- 🔜 **Off-site copy of the backups** (plan §6: "to another EU location"). Today `--fetch-backups` copies them to this
  machine; a second place (an EU storage box, or a NAS) is to decide. They sit in
  `/subsites/api.webweaver.be/backups/<app>/` on the host, readable by the api FTP user (they're encrypted).
- 🔜 **Monitoring** (plan step 3a): an outside uptime check of `/v1/version`, and a mail on `critical` log lines.
- 🔜 **Watch:** PHP's time limit (the AI scan takes up to 25 s), upload size (photos up to 5 MB: `upload_max_filesize`
  and `post_max_size` at least 6M), the disk quota for photos and backups.
