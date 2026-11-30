# Cask & Label API

The server of Cask & Label: `https://cask-and-label-api.webweaver.be/v1`. A CodeIgniter 4 app on
[`webweaver-api-core`](https://github.com/woofdirk/webweaver-api-core) (accounts, sign-in, files, sync helpers,
Premium), with one MySQL database of its own. Specs (source of truth): [`../docs/spec/`](../docs/spec/).

**Legend:** ✅ built · 🔜 planned.

| Part | State |
|---|---|
| App on the core, routes under `/v1`, Cask & Label's core settings (`app/Config/WebweaverCore.php`) | ✅ |
| Schema: profiles, groups, members, invite codes, catalog admins, bottles, bottle photos, holders, tastings, app releases (from the 12 Supabase migrations) | ✅ |
| Migrations on deploy: `scripts/deploy-server.sh --all` (dry run → upload → `POST /v1/system/migrate` → check → audit) | ✅ |
| Visibility layer (`app/Libraries/Visibility.php`): read and write rules of `01-rights.md`, tested on the isolation cast | ✅ |
| `GET /me`, `PUT /me/profile`, groups, invite codes, leaving, tasting evening, free group (P-1 to P-3), membership eraser | ✅ |
| Isolation tests over HTTP and the route-guard test (`IsolationTest::ROUTES` lists every app route) | ✅ for the routes so far |
| Bottles (sync `PUT` with holders and photo manifest, photo uploads, search, delete, "on my list"), tastings; erasers for tastings and bottles | ✅ |
| Group snapshots (ETag without the signed links), `GET /me/data` (restore), `GET /me/changes` | ✅ |
| Shared bottles keep their photos after the creator's account is deleted; unused ones cleaned up (`A-BOT-6`, `php spark cask:cleanup`) | ✅ (needs `webweaver-api-core` with `FileStore::release`) |
| `GET /releases/{platform}` (public), `GET /account/export` | ✅ |
| AI label scan `POST /scan`: Claude (`claude-opus-5-5`, effort `low`) through the official `anthropic-ai/sdk` with Guzzle, structured output, refusal fallbacks, Premium and 30/day on the server | ✅ (needs `ANTHROPIC_API_KEY` in `.env`) |
| Nothing left of the API spec; next: hosting (plan step 3) | 🔜 |

## Running it

```bash
cd server
cp env .env                                       # local values; never commit .env
docker compose up -d                              # API on http://localhost:8091, mail (Mailpit) on http://localhost:8026
docker compose run --rm app composer install
docker compose run --rm app vendor/bin/phpunit    # tests, on the cask_and_label_test database (files in /tmp)
API_URL=http://localhost:8091 ../scripts/deploy-server.sh --migrate   # migrate the dev database, as on deploy
```

The compose project is named `cask-and-label-api`: WoofPilot's compose file is also in a folder called `server`, and
without its own name the two would share containers and the database volume.

## Schema

The core's tables come from its own migrations (`users`, sessions, `files`, `sync_tombstones`, `subscriptions`, …).
The app's are in `app/Database/Migrations/`, timed after the core's, and point at `users.id` (the internal number);
the API only ever shows UUIDs (`users.public_id`, which keeps the Supabase user id after the move).

- **Synced tables** (`bottles`, `tastings`): the phone makes the id; `SyncColumns` adds `created_at`, `edited_at`
  (who wins) and `updated_at` (the changes feed's order).
- **Lists** (cask types, flavour words, sources) are JSON arrays, always present.
- **Photos** are the core's `files`. A bottle or photo row announces the file's SHA-256 first; the file follows, and
  `…file_id` stays null until then.
- **What the database guarantees:** a bottle with tastings can't be deleted; a deleted account empties `created_by`
  of bottles, groups and invites (they stay for others); deleting a group never deletes tastings (they become
  private); invite codes are unique. Everything else (lengths, allowed values, rights) is checked in PHP, so the same
  rules hold on MySQL and MariaDB.
- Not ported: `bottle_proposals` (no app uses it, `01-rights.md` §7), the old UUID invite tokens, and
  `tastings.photo_path` (not in the API contract).

## Deploying

As WoofPilot, one instance per target on the Combell host: the test copy and production. The whole first setup, in
order, is in [`GO_LIVE.md`](GO_LIVE.md):

- The sites (DNS, folder, subsite, HTTPS) and the `.env` upload are done by hand (decided 30 Nov 2026).
- `scripts/setup-host.py --target test|prod [--apply]`: checks the site; makes the database, the `.env` with fresh
  secrets and the scheduled tasks through Combell's API (dry run by default; optional, the panel works too).
- `scripts/deploy-server.sh --target test|prod [--first | --all | --check | --fetch-backups]`: the writable folders, the
  release (upload, migrate, check, audit), backups off the host over FTP.
- Scheduled tasks on the host: `bin/cron-5min.sh` (account deletions) and `bin/cron-nightly.sh` (cleanups and the
  encrypted backup, `bin/backup.sh`). `scripts/backup-keys.sh` makes the backup key pair once;
  `scripts/restore-backup.sh` restores one into a fresh local database.
