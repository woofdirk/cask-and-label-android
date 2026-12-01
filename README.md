# Cask & Label – Android

Native Android companion of the Cask & Label iOS app ("Whisky journal met vrienden"), in Kotlin with Jetpack
Compose, on **our own Cask & Label API** (`server/` in this repo; since 1 Dec 2026, before that Supabase). Decision 2026-11-03 in
the iOS repo (`wwpilot/cask-and-label`, DECISIONS.md): Dirk builds the Android app in its own repo; spec in
Dropbox `Woofpilot/other-business-ideas/Cask-and-Label/spec-voor-dirk.md`, section 12.

Package / application id: `be.webweaver.apps.caskandlabel`. Min SDK 26, target 37. Dutch is the default language.

**Moved off Supabase (decided 28–29 Nov 2026, Android done 1 Dec):** the app uses our own PHP/MySQL API at
`https://cask-and-label-api.webweaver.be/v1`. The server code will live in `server/` of this repo and its specs in
[`docs/spec/`](docs/spec/README.md) (source of truth; copied to Dropbox with `scripts/sync-spec-to-dropbox.sh`).
Plan: Dropbox `Woofpilot/decisions/2026-11-28-webweaver-api-plan.md`. No new Supabase code in the app.

## Setup

1. Debug builds talk to the **test API** (`https://cask-and-label-api-test.webweaver.be/v1/`), release builds to
   production. To use the Docker server of `server/` instead (its mails land in Mailpit, `http://localhost:8026`):

   ```
   adb reverse tcp:8091 tcp:8091
   ./gradlew installDebug -Papi.baseUrl=http://localhost:8091/v1/
   ```
   or put `api.baseUrl=http://localhost:8091/v1/` in `local.properties` (git-ignored). On the emulator, `10.0.2.2`
   timed out for the app (not for `adb shell`); `adb reverse` with `localhost` works.
2. Build: `./gradlew assembleDebug` (APK: `app/build/outputs/apk/debug/app-debug.apk`); tests:
   `./gradlew testDebugUnitTest`. Gradle needs a full JDK; the system Java 21 on this machine is a JRE only, so
   use Android Studio's JDK or the one Gradle downloaded:
   `JAVA_HOME=~/.gradle/jdks/eclipse_adoptium-25-amd64-linux.2 ./gradlew assembleDebug`.
3. Deploy: `cd ~/AndroidStudioProjects/cask-and-label-android && JAVA_HOME=~/.gradle/jdks/eclipse_adoptium-25-amd64-linux.2 ./gradlew installDebug`

## Moving your own data from Supabase (one-off)

1. `python3 scripts/export-supabase.py`: signs in to Supabase as you (password not shown), reads only, and saves your
   profile, tastings, bottles and photo files in `~/cask-and-label-export/<date-time>/` (outside the repo).
2. Make the new account in the app and confirm its address.
3. `python3 scripts/import-to-api.py <that folder> --target test --dry-run`, then without `--dry-run`: same ids, your
   tastings private, photos sent once; safe to run again (later also `--target prod`). Others' bottles and tasting
   photos are listed, not imported.

## What is in it (0.1)

**Offline-first** (`docs/spec/03-sync.md`): the phone keeps a working copy per account (`files/accounts/<id>/`,
JSON) and everything is shown from it; the server decides what comes down (its visibility layer). Saving a tasting
or bottle and deleting a tasting work without a connection: the change goes into a queue (`core/SyncQueue`, as iOS
`CaskCore.SyncQueue`) and a sync round (`data/Sync`) sends it when the app opens or comes to the front, the network
comes back, after each change, and from `SyncJob` in the background. A round then pulls: a restore once, my changes
from other devices (`/me/changes`), the group snapshots (with ETag), missing label photos (kept by SHA-256).
Groups, invites, the profile and signing in stay online only.

- **Account**: create an account / sign in with e-mail + password (≥ 10 chars), session kept on the device;
  first sign-in asks your display name + 18+ confirmation and creates the `profiles` row; rename; sign out.
- **Journal**: one row per bottle (label photo, flavour profile, cask types, group labels, average score,
  number of tastings) with your own tastings and those shared with your groups; search, group chips
  (Alles / Privé / each group), sort by date, score or name; pull to refresh.
- **Bottle**: facts, label photo, average, every visible tasting (taster, date, group or Privé, notes, tags,
  price); delete your own tasting; "Nog een tasting".
- **New tasting**: search bottles you may see (approved, your own, tasted in your groups) or add a new bottle
  (name, brand, distillery, kind, country, region, age, ABV, volume, peated, cask types, features, flavour
  profile suggested with the iOS rule) with an optional label photo (camera or gallery → JPEG ≤ 2000 px,
  announced with its SHA-256 in `PUT /bottles/{id}`, then uploaded once to `…/label/file`); the bottle is `pending`
  and you become its holder
  ("Fles van"). Then score 1–10 in half stars, nose/palate/finish, flavour tags, own price, date and time,
  **Delen met: Privé / <groep>**.
- **Groups**: list with member count, create, join with a 6-character code (typed or QR scan), group screen
  with members, the group's tastings and leave (your tastings become private); admins invite: code + QR
  (`caskandlabel://join/<code>`) + share text, and revoke a code.
- **Links**: `caskandlabel://join/<code>` opens the join dialog.
- **Account**: a new e-mail account confirms its address with the 8-character code from the mail
  (`VerifyScreen`). The session token is kept encrypted with an Android Keystore key.
- **No connection**: a banner; you see what the phone kept and can still save. **Settings → Gegevens** shows how
  many changes wait, and the ones the server refused, with "Opnieuw proberen" and "Laten vallen".
- **Parity logic** in `core/` with unit tests: `Score` (half steps 2–20, "7,5"), `BottleTitle` (age in the
  title), `Vocabulary` (same lists and flavour-profile rule as `CaskCore`), `InviteCode`, `Journal` (rows per
  bottle, group scope, search, sort).

## Not (yet) in it

- On-device label reading (OCR), barcode, back-label and box photos, photo quality check, online lookup
  (Wikidata / Open Food Facts) — iOS prototype features.
- Full Drankdozijn filter screen and Insights (patterns, top, value for money, suggestions).
- Editing a bottle or a tasting after saving; choosing other holders; deleting bottles or photos.
- Export/import (BackupArchive JSON), account deletion, English translation (`values-en`).
- Removing members or renaming a group as admin.
- Release signing / Play Console.

The server contract follows the migrations in the iOS repo up to 0.31 (7 migrations). iOS 0.32–0.36
(`docs/spec/api-contract.md`, `parity-checklist.md`, migration 8) were not yet committed when this was built.
