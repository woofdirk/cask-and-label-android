# 02 – API contract

One contract for the iOS and the Android app. The **rules** (who may, limits, behaviour) are here; the exact shapes
will also be in `openapi.json`, generated from the server code (as WoofPilot: `scripts/generate-openapi.sh`, never
edited by hand, checked by the server tests). Rights: [01-rights.md](01-rights.md). Sync behaviour:
[03-sync.md](03-sync.md).

**Legend:** ✅ built · 🔜 planned · ❓ undecided. Everything here is 🔜.

**Base URL:** `https://cask-and-label-api.webweaver.be/v1` (test copy: `https://cask-and-label-api-test.webweaver.be/v1`).
Paths below are relative to it. Parts marked **core** come from `webweaver-api-core` and are the same for every app.

## 1. Conventions (core)

- JSON bodies, `Content-Type: application/json`, UTF-8. Photo files are raw `image/jpeg` bodies.
- **Names in JSON are camelCase** (`scoreHalfSteps`, `groupId`).
- **Times are ISO 8601 in UTC with milliseconds**, both ways: `2026-11-29T18:04:12.345Z`. This differs from
  WoofPilot, which uses epoch milliseconds from the app; Cask & Label has many dates (tasted at, evening), and one
  format both ways is simpler.
- **IDs are lower-case UUIDs** (v4). No database number ever leaves the server (as WoofPilot); a server test fails on
  any integer ID in a response.
- **Headers on every call:**
  - `Authorization: Bearer <token>` (except the public calls in section 9);
  - `Accept-Language: nl-BE` (or `en`, …): error messages come back in that language (NL and EN, EN as the fallback);
  - `X-Client: ios/0.61 (61)` or `android/0.2 (2)`: platform, version and build. Used for the update check and
    support; not a security check.
- **Errors** (new shape, for all apps on the core):
  ```json
  { "error": "not_a_member", "message": "Je bent geen lid van deze groep.", "fields": { "name": "…" } }
  ```
  `error` is a fixed code the app can act on, `message` is readable text in the asked language, and `fields` comes
  only with `invalid_field`. WoofPilot keeps its own `{"error": "message"}` until it moves onto the core.
- **Status codes:** `200`/`201`/`204` fine · `304` not changed (ETag) · `401` no valid token · `403` not allowed
  (for a row you can read; also `premium_required`, `verify_required`) · `404` not found **or** not readable
  (`01-rights.md` principle 4) · `409` conflict · `410` gone · `413` too large · `422` invalid input · `429` too many
  requests (with `Retry-After` in seconds) · `5xx` server trouble.
- **Pages:** lists that can grow take `?limit=` (default 100, max 500) and `?cursor=`, and answer
  `{ "items": [...], "nextCursor": "…" | null }`.
- **Rate limits** per account (signed in) or per IP (public), per route, not per ID (as WoofPilot since 3 Oct). The
  numbers are in the tables below and in the server's config.
- **Versions:** a breaking change gets `/v2`; `/v1` keeps working until `app_releases.minimumBuild` has moved every
  phone past it.

## 2. Sign-in and sessions (core)

Three ways in; each gives the same kind of session.

| Call | Body | Answer | Limits and errors |
|---|---|---|---|
| `POST /auth/apple` | `{identityToken, nonce, deviceName?}` (the name goes in `PUT /me/profile`) | `200 {user, token, expiresAt, isNew}` | 10/min per IP. The server checks the identity token against Apple's public keys (issuer, audience = the iOS app ID, expiry, nonce). The account is found by Apple's user ID (`sub`), which stays the same after the move from Supabase. Never linked to an email account by its address. `401 sign_in_failed` (✅ built in the core, 29 Nov) |
| `POST /auth/google` | `{idToken, nonce, deviceName?}` | same | 10/min per IP. Checked against Google's public keys. Audience = the **web** client id: Android's Credential Manager puts the `serverClientId` there, not the Android client id (later also the iOS client id). The `nonce` the app gave Google must come back in the token, as is (Apple hashes it; Google doesn't). Found by Google's `sub`, never linked by email. `401 sign_in_failed` (✅ built in the core, 29 Nov) |
| `POST /auth/register` | `{email, password, deviceName?}` | `201 {user, token, expiresAt}` and a confirmation code by mail | as WoofPilot: 5/min; `422` invalid or taken email, password shorter than 10 or a common one |
| `POST /auth/login` | `{email, password, deviceName?}` | `200 {user, token, expiresAt}` | as WoofPilot: 10/min, lock after 5 failures, the same answer for an unknown email |
| `POST /auth/verify/send`, `POST /auth/verify` | `{code}` | as WoofPilot | as WoofPilot |
| `POST /auth/password/forgot`, `POST /auth/password/reset`, `PUT /auth/password` | | as WoofPilot | as WoofPilot. Replaces Supabase's recovery mail (iOS 0.33) |
| `POST /auth/logout` | | `204`; ends this session | |

- `user` = `{id, email | null, verified, providers: ["apple" | "google" | "password"]}`. An Apple account usually
  has no email (iOS asks Apple for none, 0.36).
- **Email confirmation is on** (iOS `CLAUDE.md`: "vóór de eerste vrienden weer aanzetten, met een eigen
  mailserver"; the core sends the mail). Until an email account is confirmed, every data route answers
  `403 verify_required`, as WoofPilot. Apple and Google accounts count as confirmed.
- **Tokens:** opaque, stored only as a SHA-256 hash, valid until a number of days without use (`sessionIdleDays`).
  WoofPilot uses 30. ✅ **Decided 29 Nov (Dirk): 180 for Cask & Label.** People open a whisky journal now and then,
  and an expired session means a sign-in before the queue can go up (`03-sync.md` §3). Configurable per app.
- 🔜 **Later, not built now:** the session list and "sign out other devices" (WoofPilot has them), and email accounts
  adding Apple or Google.

## 3. Account and profile

✅ **Built 30 Nov** (`server/`): all calls of this section. `GET /account/export` needs only a sign-in (no confirmed address or profile), like `DELETE /account`; it also lists the invite codes I made and the bottles on my list. `profile` is `{displayName, adultConfirmedAt}`. `GET /me/data` takes `limit` 1–500 (default 100); a cursor it can't read answers `422`.

| Call | Body | Answer | Notes |
|---|---|---|---|
| `GET /me` | | `200 {user, profile, premium}` | `profile` is `null` until it's made. `premium` as in section 8 |
| `PUT /me/profile` | `{displayName, adultConfirmedAt}` | `200 {profile}` | Creates or changes my profile (`R-PRO-2`, `R-PRO-3`). `displayName` 1–40 characters. `adultConfirmedAt` is kept from the first call and not changed later (the 18+ check of the first start). Every data route answers `403 profile_required` until the profile exists |
| `GET /me/data` | `?cursor=&limit=` | `200 {items, nextCursor}` | **Restore** (`03-sync.md` §6): my bottles (with holders and photos), the group mates' bottles on my list, my tastings. `items` are `{type: "bottle" | "tasting", …}` |
| `GET /me/changes` | `?since=` | `200 {items, cursor, more}` or `410 reset_required` | **From my other devices** (`03-sync.md` §6): my own rows changed after `since`, deleted ones as `{type, id, deleted: true}`. First call without `since`. 60/min |
| `GET /account/export` | | `200`, a JSON file | GDPR export of everything about me: account (no hashes), profile, bottles, photos (as links), holders, tastings, memberships, premium status. 5/min |
| `DELETE /account` | email accounts: `{password}`; Apple: `{identityToken, nonce, authorizationCode}` from a new Sign in with Apple; Google: `{idToken, nonce}` from a new Google sign-in (✅ built in the core, 29 Nov; the app's own data through its eraser) | `202 {deleted: true}` | 5/min. Proves it's me, then `A-ACC-1`: sessions end at once, and the data goes in the background (as WoofPilot's `AccountDeletion`). **Apple:** the server swaps the `authorizationCode` for a token at Apple and revokes it, which Apple requires. A sign-in at the moment of deleting avoids storing Apple tokens all the time. `403 reauth_failed` |

## 4. Groups

| Call | Body | Answer | Rights, limits, errors |
|---|---|---|---|
| `GET /groups` | | `200 {items: [group]}`, `ETag` | My groups (`R-GRP-1`, `R-MEM-1`). `If-None-Match` → `304`. 60/min |
| `POST /groups` | `{name}` | `201 {group}` | `A-GRP-1`. `name` 1–60. `403 premium_required` (`P-1`). 10/min |
| `GET /groups/{id}/snapshot` | | `200 {group, tastings, bottles}`, `ETag` (holders are inside each bottle) | Everything of the group I may read (`03-sync.md` §5). `304` on the same ETag. 60/min |
| `POST /groups/{id}/invites` | | `201 {invite}` | `A-INV-1`: admins only (`403 not_admin`); `403 premium_required` (`P-2`). 20/min |
| `GET /groups/{id}/invites` | | `200 {items: [invite]}` | Codes that still work (`R-INV-1`), admins only |
| `DELETE /groups/{id}/invites/{inviteId}` | | `204` | Revoke (`A-INV-2`), admins only |
| `POST /invites/accept` | `{code}` | `200 {group}` | `A-INV-3`. Any case, spaces and dashes ignored. Unknown, revoked and expired codes all answer `404 invalid_code`. Already a member: `200` with the group. **10/min and 30/hour per account, 30/hour per IP** (`G-6`) |
| `POST /groups/{id}/leave` | `{keepAsPrivate}` | `204` | `A-GRP-5`, then `A-GRP-6` |
| `POST /groups/{id}/evening/start` | | `200 {group}` | `A-EVE-1`, members. 10/min |
| `POST /groups/{id}/evening/stop` | | `200 {group}` | `A-EVE-2`, members. 10/min |
| `PUT /me/free-group` | `{groupId}` | `200 {premium}` | `P-3`: once, without Premium, one of my own groups. `409 already_chosen`, `403 not_allowed` |

Not now (`01-rights.md` §7): renaming, roles, removing a member.

✅ **Built 30 Nov** (`server/`): all calls of this section. The group's `etag` is its snapshot's ETag; `GET /groups`
itself also answers with an `ETag` header and `304`.

**group:**
```json
{
  "id": "…", "name": "Whisky vrienden", "createdAt": "…", "myRole": "admin",
  "members": [ { "userId": "…", "displayName": "Erik", "role": "admin", "joinedAt": "…" } ],
  "tastingStartedAt": "…" , "tastingEndedAt": null,
  "isFreeGroup": true, "etag": "…"
}
```
`isFreeGroup` (only for my own groups) tells the app whether "Nodig uit" is free (`P-2`); the server decides anyway.

**invite:** `{id, code: "K7MQ2X", createdAt, expiresAt}`. A code is valid for `inviteCodeDays` (config, 30) after it's
made (`G-6`).

## 5. Bottles

| Call | Body | Answer | Rights, limits, errors |
|---|---|---|---|
| `PUT /bottles/{id}` | bottle (writable fields), `holders`, `labelPhoto`, `photos` | `200`/`201 {bottle, upload, ignored, stale?}` | `R-BOT-2`/`R-BOT-3` and `03-sync.md` §3. `403 bottle_locked` (not pending any more), `409 id_taken`, `410 gone`, `422 invalid_field`. 120/min (writes) |
| `GET /bottles/{id}` | | `200 {bottle}` | `R-BOT-1`, with holders I may see and signed photo URLs. `404` |
| `GET /bottles` | `?q=` (2–100 characters) | `200 {items}` | Search others' bottles I may read (`R-BOT-1`) on name, brand, distillery, or an exact barcode. At most 50, by name. 30/min |
| `DELETE /bottles/{id}` | | `200 {result: "deleted" | "keptForOthers"}`, or `204` | My tastings of it go first, then the bottle if `R-BOT-5` allows, else `keptForOthers` (it stays for others' tastings, without me). `204` if missing or unreadable |
| `PUT /bottles/{id}/holders/me` | | `204` | "Zet op mijn lijst" for someone else's bottle (`R-HOL-2`) |
| `DELETE /bottles/{id}/holders/me` | | `204` | Off my list (`R-HOL-3`) |
| `PUT /bottles/{id}/label/file` | JPEG | `204` | `R-FIL-2`, `R-FIL-3`. Header `X-Content-SHA256` must match the body and the bottle's `labelPhoto.sha256` (`422 hash_mismatch`). `413 file_too_large`. 30/min |
| `PUT /bottles/{id}/photos/{photoId}/file` | JPEG | `204` | same, for a back or box photo listed in `photos` |

**bottle**, in answers:
```json
{
  "id": "…", "name": "Lasanta", "brand": "Glenmorangie", "distillery": "Glenmorangie", "kind": "Single Malt",
  "country": "Schotland", "region": "Highland", "ageYears": 12, "vintage": null, "abv": 43.0, "volumeCl": 70.0,
  "caskTypes": ["Sherry Cask"], "caskDetails": [], "features": [], "peated": false,
  "flavorProfile": "Vol & Rond", "flavorWords": ["rozijn"], "description": null,
  "barcode": "…", "labelText": "…", "place": "Tain", "founded": 1843, "owner": "LVMH", "website": "…",
  "articleUrl": null, "sources": ["Wikidata"], "externalIds": {"whiskybase": "12345"},
  "guidePriceEur": null, "status": "pending", "visibility": "groups",
  "createdBy": { "userId": "…", "displayName": "Erik" },
  "holders": [ { "userId": "…", "displayName": "Erik", "addedBy": "…" } ],
  "labelPhoto": { "sha256": "…", "url": "https://…", "urlExpiresAt": "…" },
  "photos": [ { "id": "…", "kind": "back", "text": "…", "sha256": "…", "url": "https://…", "urlExpiresAt": "…" } ],
  "createdAt": "…", "updatedAt": "…", "editedAt": "…"
}
```

**Writable** in `PUT`: all fields above **except** `status`, `guidePriceEur`, `externalIds` (catalog only, `R-BOT-4`),
`createdBy`, `createdAt` and `updatedAt`. Plus `editedAt` (required), `holders: [userId]`, `labelPhoto: {sha256} |
null`, and `photos: [{id, kind, text, sha256}]`.

**Field limits** (🔜 new; Supabase had only the checks marked *):
| Field | Limit |
|---|---|
| `name` | required, 1–200 characters |
| `brand`, `distillery`, `kind`, `country`, `region`, `place`, `owner` | at most 100 |
| `description`, `labelText` | at most 4,000 |
| `website`, `articleUrl` | at most 500, `http(s)` only |
| lists (`caskTypes`, `caskDetails`, `features`, `flavorWords`, `sources`) | at most 50 items of at most 60 characters |
| `ageYears` * | 0–100 |
| `vintage` * | 1800–2200 |
| `abv` * | 0–100, one decimal |
| `volumeCl` * | more than 0, at most 10,000 |
| `founded` * | 1500–2200 |
| `flavorProfile` * | one of `Licht & Bloemig`, `Fruitig & Kruidig`, `Vol & Rond`, `Krachtig & Rokerig` |
| `visibility` * | `private` or `groups` |
| `photos` | at most 5 (with the label: 6 photos per bottle, as the app allows); `kind` `back` or `box` |

The server uses the stored, cleaned values (trimmed, empty → `null`) and returns them.

**Answer of `PUT /bottles/{id}`:** `{bottle, upload, ignored, stale?}`. `upload` lists what to send next, in order:
`"label"` for `PUT …/label/file`, and photo ids for `PUT …/photos/{photoId}/file`; empty when the server has every
file. `ignored` lists the holder ids that were skipped (`R-HOL-2`). `stale: true` only for an older edit (nothing
changed). `labelPhoto` and each photo carry `url` and `urlExpiresAt`, both `null` until the file is uploaded.
`barcode`: at most 64 characters.

✅ **Built 30 Nov** (`server/`): all calls of this section and of §6. Search treats `%` and `_` as plain characters.

## 6. Tastings ("scores" in the app)

| Call | Body | Answer | Rights, limits, errors |
|---|---|---|---|
| `PUT /tastings/{id}` | tasting (writable fields) | `200`/`201 {tasting, stale?}` | `R-TAS-2`/`R-TAS-3` and `03-sync.md` §3–4. `403 not_a_member` (the group), `422 bottle_unknown` (not on the server or not readable, `G-3`), `409 id_taken`, `410 gone`. 120/min (writes) |
| `DELETE /tastings/{id}` | | `204` | `R-TAS-4`. Also `204` if missing or unreadable |

**tasting:**
```json
{
  "id": "…", "bottleId": "…", "userId": "…", "groupId": null,
  "scoreHalfSteps": 15, "nose": "…", "palate": "…", "finish": "…", "flavorWords": ["vanille"],
  "pricePaidEur": 54.95, "tastedAt": "…", "createdAt": "…", "updatedAt": "…", "editedAt": "…"
}
```
Writable: everything except `userId`, `createdAt` and `updatedAt`. `groupId` is always sent; `null` = private (so
making it private again reaches the server, as iOS does today). `scoreHalfSteps` 2–20 (1–10 stars, halves allowed).
`nose`, `palate`, `finish` at most 4,000 characters. `pricePaidEur` 0–100,000. In snapshots, a tasting also carries
`displayName` (the taster) and `bottle: {id, name, ageYears}`.

## 7. Photo files

- URLs in answers are **signed links** to `GET /files/{fileId}?exp=…&sig=…`, valid 1 hour (`R-FIL-1`). The signature
  (HMAC with a server secret) covers the file and the expiry. No bearer token is needed, so image loaders on both
  platforms can use the URL as is. After `exp`: `403 link_expired`, and the app asks again for the bottle or the
  snapshot (`03-sync.md` §8). A wrong signature or a deleted file answers `404 not_found`. 600 per minute per address.
  ✅ Built in the core (29 Nov): `FileStore`, `FileUpload`, `GET /files/{id}`.
- Answers carry `Cache-Control: private, max-age=3600`. The apps cache by `sha256` anyway.
- Files are stored outside the web folder, per bottle, under names the server picks (`R-FIL-2`, gap `G-4`).

## 8. Premium, trial and AI scan

| Call | Body | Answer | Rights, limits, errors |
|---|---|---|---|
| `GET /premium` | | `200 {premium}` | |
| `POST /premium/trial` | `{startedAt?}` | `200 {premium}` | `P-5`: once per account. `startedAt`: a trial begun on the phone before signing in keeps its end (at most 30 days back; a time in the future counts as now). `409 trial_used`, `409 already_premium`, `422 invalid_field`. Needs a confirmed address. 10/min |
| `POST /premium/apple` | `{signedTransaction}` | `200 {premium}` | iOS, after a purchase or "Herstel aankopen", and when the app starts with an active subscription. The server checks the StoreKit 2 JWS (Apple's certificate chain), the app ID and the product. It binds the original transaction to this account: StoreKit's `appAccountToken` is set to the user ID at purchase (🔜 iOS change). One subscription serves one account at a time: the account in `appAccountToken` wins; a purchase without it goes to the first account that brings it. Sandbox transactions (TestFlight, App Review) count too. `409 claimed_by_other_account`, `422 purchase_invalid`. 10/min |
| `POST /premium/google` | `{purchaseToken, productId}` | `200 {premium}` | Android, the same moments. The server asks Google (Play Developer API, `subscriptionsv2.get`, with a service account) and binds it to the account (`obfuscatedAccountId` = user ID at purchase). It also **acknowledges** the purchase, so the app doesn't have to (Google refunds it otherwise after 3 days). On hold or paused counts as no Premium. Same errors, and `503 store_unavailable` when Google doesn't answer (try again later). 10/min |
| `POST /scan` | JPEG (the label), header `X-Content-SHA256` | `200 {result, confidence}` | `P-4`: `403 premium_required`; `429 scan_limit` (30 per day per account, `Retry-After` until midnight Europe/Brussels). At most 5 MB. Timeout 30 s → `504 scan_timeout`; the AI service busy or down → `503 scan_unavailable` (neither counts). 10/min |

**premium:**
```json
{
  "status": "free | trial | active", "until": "…" ,
  "source": "apple | google | trial | null",
  "trialStartedAt": null, "canStartTrial": true,
  "freeGroupId": "…", "canChooseFreeGroup": false,
  "aiScansLeftToday": 30
}
```
- ✅ **Built in the core (30 Nov), minimal version (plan 2c):** the server remembers each subscription's end date. It
  doesn't ask Apple or Google again by itself yet: a renewal becomes known when the app sends the renewed transaction
  or purchase, which **both apps do when they start** (iOS: `Transaction.currentEntitlements` and
  `Transaction.updates`; Android: `queryPurchasesAsync`). An older transaction sent late never shortens the end date.
  Without Premium the AI scan is off, and the apps keep using the free scan on the phone.
- 🔜 **Later (plan 2d):** Apple's App Store Server Notifications and Google's Real-time Developer Notifications, so the
  server knows about a renewal, cancellation or refund without the app.
- Insights' Premium parts (`P-6`) stay a check in the app.
- Product IDs: Apple `be.webweaver.apps.caskandlabel.ios.premium.monthly` and `….yearly` (`CaskCore.Premium`); Google:
  🔜 to be made in Play Console. Both lists are in the server's config.

**AI scan:**
- The server sends the photo to Claude (the newest suitable model, set in config) with a fixed prompt, and returns
  `result` in the bottle's field names (`name`, `brand`, `ageYears`, `abv`, `caskTypes`, …, each only when found),
  plus `confidence` (0–1) per field.
- The photo isn't kept after the scan. Only the scan count is stored (per account per day, for `P-4`).
- The Claude API key is only in the server's `.env`. The privacy policy names Anthropic as a processor for label
  photos (already agreed).
- ✅ **Built 30 Nov** (`server/`): `claude-opus-5-5` at effort `low` (plain extraction; both in config), with
  structured output (a fixed JSON schema: every field as `{value, confidence}`), server-side refusal fallbacks
  (`fallbacks: "default"`), one attempt with a 25 s timeout. Fields read: name, brand, distillery, kind, country (in
  Dutch), region, place, ageYears, vintage, founded, abv, volumeCl, peated, caskTypes, caskDetails, features,
  flavorWords, labelText. Every value passes the same checks as `PUT /bottles`; the rest is left out. `result` has
  only what was found; `confidence` the same keys, 0–1. Each scan's token use is in the server log (`scan model=…`).
- 🔜 Later: the catalog step ("eens herkend … is de volgende scan gratis"), for example a lookup by barcode first.

## 9. Public calls (core)

| Call | Answer | Limits |
|---|---|---|
| `GET /releases/{platform}` (`ios` or `android`) | `200 {latestBuild, latestVersion, minimumBuild, message, updateUrl, updatedAt}`; `404` while the platform has no row | 60/min per IP. `R-REL-1`. Changed by the deploy script or directly in the database (`R-REL-2`). ✅ Built 30 Nov |
| `GET /version` | `200 {server, build, deployedAt, api: "v1"}` | 60/min per IP. As WoofPilot |
| `GET /files/{fileId}?exp=&sig=` | the JPEG | signed links, section 7 |
| `POST /system/migrate` | runs migrations | header `X-Migrate-Secret`. Not for the apps (as WoofPilot) |

Scheduled jobs (deleting accounts in the background, removing expired codes and delete markers after 180 days,
nightly backups) run from the host's crontab as `php spark …` commands, not over HTTP.

## 10. Error codes

| Code | Status | Meaning |
|---|---|---|
| `invalid_token` | 401 | missing, wrong or expired token |
| `sign_in_failed` | 401 | Apple or Google identity token not accepted (the reason is only in the server log) |
| `verify_required` | 403 | email account not confirmed yet |
| `profile_required` | 403 | make the profile first (`PUT /me/profile`) |
| `premium_required` | 403 | needs Premium or the trial (`P-1`, `P-2`, `P-4`) |
| `not_admin` | 403 | only a group admin may do this |
| `not_a_member` | 403 | not a member of that group |
| `bottle_locked` | 403 | the bottle isn't pending any more, so it can't be changed |
| `not_allowed` | 403 | any other rule in `01-rights.md` |
| `reauth_failed` | 403 | deleting the account: password or new sign-in not accepted |
| `link_expired` | 403 | signed file link too old |
| `not_found` | 404 | doesn't exist, or you may not read it |
| `invalid_code` | 404 | invite code unknown, revoked or expired |
| `id_taken` | 409 | ID belongs to someone else's row |
| `already_chosen`, `trial_used`, `already_premium`, `claimed_by_other_account` | 409 | see sections 4 and 8 |
| `purchase_invalid` | 422 | the store transaction or purchase token couldn't be confirmed |
| `store_unavailable` | 503 | Google Play didn't answer; try again later |
| `gone`, `reset_required` | 410 | deleted; or the changes cursor is too old |
| `file_too_large` | 413 | more than 5 MB |
| `invalid_field` | 422 | with `fields` |
| `bottle_unknown`, `hash_mismatch`, `invalid_file` | 422 | see sections 5 and 6; `invalid_file`: not a JPEG (checked by its content) |
| `rate_limited`, `scan_limit` | 429 | with `Retry-After` |
| `scan_timeout` | 504 | the AI scan took too long; try again |
| `scan_unavailable` | 503 | the AI service is busy or down; try again later (the scan doesn't count) |
| `server_error` | 500 | logged with an ID that the message shows, for support |

## 11. What iOS calls today, and what replaces it

| iOS 0.60 (Supabase) | New |
|---|---|
| `auth.signInWithIdToken` (Apple), `signUp`, `signIn`, `resetPasswordForEmail`, `verifyOTP`, `auth.update(password)` | section 2 |
| `profiles` select, insert, update | `GET /me`, `PUT /me/profile` |
| `groups` select with members | `GET /groups` |
| `rpc create_group`, `create_invite`, `accept_invite_code`, `leave_group`, `start_tasting`, `stop_tasting` | section 4 |
| `group_invites` select, update `revoked_at` | `GET /groups/{id}/invites`, `DELETE …/invites/{inviteId}` |
| `tastings` select for groups and evenings | `GET /groups/{id}/snapshot` (the evening scoreboard is computed from it) |
| `tastings` upsert, delete | `PUT`/`DELETE /tastings/{id}` |
| `bottles` upsert, delete, select (own, listed, search, evening) | section 5, `GET /me/data`, snapshots |
| `bottle_holders` upsert, delete, select | in `PUT /bottles/{id}` (`holders`), `…/holders/me` |
| `bottle_photos` upsert, delete, select; Storage upload, remove, signed URLs | in `PUT /bottles/{id}` (`photos`), section 7 files |
| `rpc delete_account` + removing own Storage files | `DELETE /account` |
| `app_releases` select | `GET /releases/ios` |

The full iOS change list and the migration steps go in `04-ios-changes.md`.
