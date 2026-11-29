# 04 – iOS: changes and migration from Supabase

For Erik: what changes in the iOS app (repo `cask-and-label`, now 0.60) to move from Supabase to our own API, and how
the switch goes without losing data. Contract: [02-api.md](02-api.md). Sync: [03-sync.md](03-sync.md). Rights:
[01-rights.md](01-rights.md).

**Legend:** ✅ built · 🔜 planned · ❓ undecided. Everything here is 🔜.

## 1. In short

- **What stays:** SwiftData as the working copy, the queue logic (`CaskCore.SyncQueue` and its tests), all screens,
  offline-first (0.48–0.49), Sign in with Apple as the main way in. Every ID stays the same.
- **What changes:** the transport. `supabase-swift` goes out; a small HTTP client against
  `https://cask-and-label-api.webweaver.be/v1` comes in. About 11 files, most of the work in `AccountSync`,
  `Groups`, `Account` and `PremiumStore`.
- **New behaviour:**
  1. Edits show up on your other devices.
  2. A photo is uploaded once.
  3. Premium, the trial month and the free group are known to the server.
  4. Invite codes expire after 30 days.
- **No key in the app any more:** the Supabase publishable key and `Secrets.xcconfig` go away. The app only needs the
  base URL.
- **Estimate:** about **5–7 days** (section 8). That's at the top of the plan's 4–6, because of the new behaviour in
  section 4.

## 2. Configuration and packages

| Now | New |
|---|---|
| SPM `supabase-swift` (2.55.4, pinned) | removed. A small client on `URLSession` + `Codable`, later the Swift side of `appweaver-client` (plan section 7). Generating the types from `openapi.json` with `swift-openapi-generator` is optional |
| `Config.xcconfig`: `SUPABASE_PROJECT_REF`, `SUPABASE_PUBLISHABLE_KEY` | `API_BASE_URL`: Debug → `https://cask-and-label-api-test.webweaver.be/v1`, Release → `https://cask-and-label-api.webweaver.be/v1` |
| `Secrets.xcconfig` (not in git) | not needed any more |
| Session kept by the Supabase library (`emitLocalSessionAsInitialSession`) | the app keeps its own token in the Keychain. It's valid until 180 days without use (`02-api.md` §2) |
| No client header | every request sends `X-Client: ios/<version> (<build>)` and `Accept-Language` |

## 3. Per file

| File | Now (Supabase) | Change |
|---|---|---|
| `Account.swift` (324 lines, ~23 calls) | `SupabaseClient`, `signInWithIdToken`, `signUp`, `signIn`, `resetPasswordForEmail`, `verifyOTP`, `auth.update`, `rpc delete_account`, `profiles` | Sign in with Apple → `POST /auth/apple` (`identityToken` and `nonce` as now). Email routes → `/auth/register`, `/auth/login`, `/auth/password/forgot`, `/auth/password/reset` (the code screen of 0.33 stays; the code now comes from our mail). The token goes in the Keychain. `ensureProfile` → `PUT /me/profile`. The state machine stays: an expired or refused token (`401`) shows the "Je bent afgemeld" bar, never a sign-in screen in front of your data (0.48). **Delete account:** first a new Sign in with Apple (Face ID), then `DELETE /account` with `identityToken` and `authorizationCode` (Apple's revocation rule, `02-api.md` §3). The app no longer deletes Storage files itself: the server does |
| `AccountSync.swift` (294 lines, ~36 calls) | upserts on `bottles`, `bottle_holders`, `bottle_photos`, `tastings`; Storage upload, list and remove; `pruneRemoved` | Bottle → one `PUT /bottles/{id}` with the fields, `holders` (the ones I set), `labelPhoto: {sha256}` and `photos: [{id, kind, text, sha256}]`. Then upload only the files in `upload` (`PUT …/label/file`, `…/photos/{id}/file`). `pruneRemoved` goes: the server removes what's no longer in the lists. A group mate's bottle on my list → `PUT /bottles/{id}/holders/me`. Tasting → `PUT /tastings/{id}` (always with `groupId`, also `null`). Deletes → `DELETE /tastings/{id}`, `DELETE /bottles/{id}` (answers `deleted` or `keptForOthers`, as now), `DELETE /bottles/{id}/holders/me`. The SHA-256 comes from CryptoKit |
| `AutoSync.swift` (216 lines) | `send` per kind; unreachable or `AuthError` → stop the round; any other error → refuse | Same flow; outcomes per status code as in `03-sync.md` §3: `2xx` and `410` done; `401`, `429`, `5xx` and no connection stop the round; `403`, `404`, `409`, `413`, `422` refuse with the error code. **New:** after each round, and when the app opens, pull `GET /me/changes` (section 4.1) |
| `CaskCore.SyncQueue` | queue logic | **unchanged** (kinds, order, refuse, retry, drop, per account) |
| `AccountRestore.swift` (192 lines) | selects on `bottles`, `bottle_holders`, `tastings`, `profiles`; photos from Storage | `GET /me/data` in pages, then the same import (`Backup.importArchive`, adds only what's missing). Photos from the signed URLs in the answer |
| `Groups.swift` (851 lines, ~33 calls) | `groups` with members; `rpc create_group`, `create_invite`, `accept_invite_code`, `leave_group`, `start_tasting`, `stop_tasting`; `group_invites`; four separate `tastings`/`bottles` queries (shared tastings, group tastings, evening scores, evening bottles) | `GET /groups` and `GET /groups/{id}/snapshot` with `If-None-Match` (ETag). **The four queries become one snapshot per group**: the group's tastings, the evening scoreboard and the evening bottles are computed on the phone from it, also offline. Actions → `POST /groups`, `…/invites`, `/invites/accept`, `…/leave`, `…/evening/start`, `…/evening/stop`, `DELETE …/invites/{id}`. A group missing from `GET /groups` → remove its saved copy (never your own data). Show `expiresAt` with each code ("geldig tot …", 30 days) |
| `BottlesView.swift` (~6 calls) | search on `bottles` with `ilike`; `bottle_photos` | `GET /bottles?q=` (at least 2 characters, at most 50 results); photos from the answer. The cleaning of `,()*%\"` for PostgREST is no longer needed |
| `RemotePhotos.swift` (116 lines) | Storage signed URLs, cache by path | URLs come with each bottle (valid 1 hour). **Cache by `sha256`** instead of by path; on `403 link_expired`, ask for the bottle or snapshot again. The old cache can simply be cleared |
| `UpdateCheck.swift` | `app_releases` select | `GET /releases/ios` (public). Same fields, camelCase |
| `Connectivity.swift` | `URLError`, Supabase `HTTPError` ≥ 500 | `URLError`, our HTTP status ≥ 500, and `429` (wait) |
| `PremiumStore.swift` | StoreKit 2; trial and free group in the Keychain | See section 5 |
| `Models.swift` | no edit time | **Add `editedAt: Date?`** to `Bottle` and `Tasting` (empty = `createdAt`), set on every edit. This is a lightweight SwiftData migration. Needed for "newest edit wins" between devices (`03-sync.md` §4) |
| `SettingsView.swift` | "Bewaar op mijn account", "Haal op van mijn account", delete account | Same buttons; delete account uses the new flow (see `Account.swift` above) |
| `Localizable.xcstrings` | Supabase error texts (often English, from the library) | **One NL and EN text per error code** (`02-api.md` §10), for refusals in Settings → Gegevens and for alerts. The server's `message` is the fallback |
| `LabelReader.swift` | free scan on the iPhone | unchanged. The AI scan (Premium) comes as `POST /scan` once it's built (`02-api.md` §8) |

## 4. New behaviour

### 4.1 Edits show up on your other devices (decided 29 Nov)

- Pull `GET /me/changes?since=<cursor>` after each sync round, when the app opens, and when it comes to the front.
  Keep the cursor per account.
- Applying (new pure logic in `CaskCore`, with tests, for example `ChangeMerge`):
  - a row from the server wins when its `editedAt` is newer than the phone's copy, **unless that row has a change
    still in the queue**;
  - `{deleted: true}` removes the row on the phone, unless it has a waiting change;
  - a row that's new to the phone is added.
- `410 reset_required` → run a restore (`AccountRestore`).

### 4.2 A photo is uploaded once

The phone computes a SHA-256 per photo and sends it in the bottle's lists. The server asks only for files it doesn't
have. Today every save of a bottle uploads all its photos again.

### 4.3 Groups from snapshots

One snapshot per group, with an ETag, replaces the four queries. Refreshing costs almost nothing when nothing
changed (`304`). During a tasting evening, refresh the evening's group every few minutes.

## 5. Premium, trial and free group (on the server, decided 28–29 Nov)

1. **Buying:** `ProductView` (`PremiumStore` line ~221) gets
   `.inAppPurchaseOptions { _ in [.appAccountToken(userID)] }` when signed in, so the purchase is tied to the
   account.
2. **Telling the server:** for each verified transaction from `Transaction.updates` and `currentEntitlements` (and
   after "Herstel aankopen" / `AppStore.sync()`), send `POST /premium/apple {signedTransaction:
   result.jwsRepresentation}`. Only when signed in. Without an account, Premium still works on the phone for the
   phone-only features (Insights); groups and the AI scan need an account anyway.
3. **Showing the status:** from `GET /premium` (or `premium` in `GET /me`). `Premium.status` on the phone stays the
   offline fallback.
4. **Trial month:**
   - Signed in: start it with `POST /premium/trial`.
   - 🔜 Proposal: when someone signs in during a trial that was started on the phone without an account, the app
     sends `POST /premium/trial {startedAt}` with the Keychain date. The server accepts a start in the past (at most
     30 days), so the end date doesn't move.
   - Once per account (P-5): a second account on the same phone gets its own trial. That replaces "one per iPhone".
5. **Free group:** the server's `isFreeGroup` and `freeGroupId` decide. "Maak dit je gratis groep" →
   `PUT /me/free-group`. Once, after the update, a choice saved in the Keychain is sent to the server (if the server
   has none yet), then the Keychain entry is removed.
6. **Errors:** `403 premium_required` on create group, invite or AI scan opens the paywall, as the local check does
   now.
7. The **debug buttons** (end or forget the trial, 0.53) work on the test copy through a small debug-only server route.
   🔜 Or Dirk resets them in the test database.

## 6. The switch, step by step

| # | Step | Who |
|---|---|---|
| 1 | API on the test copy, with the isolation tests passing | Dirk |
| 2 | iOS build against the test copy (Debug); test with two accounts and two groups, together with the Android build | Erik, Dirk |
| 3 | **Rehearsal:** export Supabase (database dump and the `bottle-photos` bucket) → import into the test copy. Check: counts per table, isolation tests, photos open, a test user signs in with Apple and sees everything | Dirk (Erik makes the export, or gives Dirk read access to the dump) |
| 4 | iOS build N ready in TestFlight, Android build ready | Erik, Dirk |
| 5 | **Freeze Supabase:** `app_releases.minimum_build` for iOS on Supabase = N, so old builds show the "update required" screen (0.46). Then revoke the write rights of `authenticated` (insert, update, delete), so nothing can be written any more | Erik |
| 6 | **Final import** into production (same script as step 3), then the checks of step 3 again | Dirk |
| 7 | Release build N (TestFlight), and set `GET /releases/ios` on the new server | Erik, Dirk |
| 8 | **After the update:** the app shows "Je bent afgemeld" once. Tap → Sign in with Apple → the server finds the same account by Apple's user ID, with the same user UUID. **So the queue, which is per account UUID, goes up as is**: changes made offline before the update aren't lost | users |
| 9 | Watch for a few weeks: refused changes, errors, support | Dirk |
| 10 | Delete the Supabase project after about 4 weeks; update the privacy policy (Supabase out, our host in), the store privacy labels if needed, and `CLAUDE.md`/`DECISIONS.md` | Erik, Dirk |

**On the phone, nothing is deleted at any step.** SwiftData stays as it is. The group cache is replaced by the
first snapshot, and the photo cache by the `sha256` cache.

### Accounts during the import

- **Apple:** the user UUID and Apple's `sub` (from Supabase `auth.identities`) are copied, so the same Apple sign-in
  finds the same account.
- **Email and password:** Supabase stores bcrypt hashes. ❓ How many email accounts are there? The old email account
  was deleted on 7 Nov, so probably none. If there are some, they set a new password with "Wachtwoord vergeten" (a
  code by mail). That's simpler than accepting old bcrypt hashes in the core.
- **Seamless sign-in instead of step 8** (a Supabase token swapped for a new session) is possible. It costs about a
  day, and isn't worth it for a handful of test users. 🔜 Not planned.

### Data during the import

- Tables as they are (UUIDs the same).
- `bottles.label_photo_path` and `bottle_photos.storage_path` become files on our server; the import computes the
  `sha256` of each file.
- Invite codes keep working, with `expires_at` = import day + 30 days (`G-6`).
- `created_by` emptied stays emptied. `catalog_admins` is copied (Erik).
- `app_releases` per platform.
- Delete markers start empty.

## 7. Docs to update in the iOS repo

| File | Change |
|---|---|
| `CLAUDE.md` | Fixed decisions: "Backend: Supabase" → own API (`cask-and-label-api.webweaver.be`); "Edge Function" → server endpoint `POST /scan`; RLS → isolation in the PHP visibility layer with ported tests; Supabase CLI and `Secrets.xcconfig` lines out; email confirmation is on |
| `DECISIONS.md` | New entry: move to our own API (plan `Woofpilot/decisions/2026-11-28-webweaver-api-plan.md`), with the decisions of 28–29 Nov |
| `docs/spec/api-contract.md` | Replace with a pointer to `Dropbox/…/Cask-and-Label/server-api/02-api.md` (the source is in the Android repo) |
| `docs/spec/datamodel.md` | Supabase parts (RLS, migrations, "Kosten en plan") → pointer to `01-rights.md`; keep the field meanings |
| `docs/spec/account.md` | Sign-in through our API, deleting with a new Apple sign-in, sessions of 180 days |
| `docs/spec/groepen.md` | Codes valid 30 days; a removed member's scores become private (`G-7`) |
| `docs/spec/verdienmodel.md` | Trial and free group on the server; once per account instead of per iPhone; `appAccountToken` |
| `docs/spec/lokaal-prototype.md` | Sync: snapshots, `/me/changes`, photos once |
| `docs/spec/parity-checklist.md` | The new items, for Android parity |
| `supabase/` | Keep until the project is deleted (step 10), then remove (git history keeps it) |

## 8. Estimate

| Part | Days |
|---|---|
| HTTP client, token in Keychain, config, error texts | 1 |
| `Account` (Apple, email, profile, deleting) | 0.5–1 |
| `AccountSync` + `AutoSync` (new transport, outcomes, photos once) | 1–1.5 |
| `Groups` (snapshots, actions, codes with an end date) | 1 |
| `AccountRestore`, `BottlesView`, `RemotePhotos`, `UpdateCheck` | 0.5 |
| `editedAt` + `/me/changes` with `ChangeMerge` and tests | 0.5–1 |
| `PremiumStore` (server status, trial, free group, `appAccountToken`) | 0.5–1 |
| Docs (section 7) | 0.5 |
| **Total** | **about 5–7** |

Not included: device tests on both platforms and the switch day (plan rows 6 and 6a, together with Dirk).
