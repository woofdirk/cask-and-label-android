# 03 – Sync: phone, queue and server

How the apps and the server keep data in step, offline-first. The rights in [01-rights.md](01-rights.md) apply to
every request. Endpoint names here are working names; [02-api.md](02-api.md) has the final contract.

**Source:** iOS 0.60: `CaskCore.SyncQueue` (the queue logic), `AutoSync` (sending), `AccountSync` (what goes up),
`AccountRestore` ("Haal op van mijn account"), `GroupStore` (groups and shared tastings, with a cache), and the iOS
spec `lokaal-prototype.md` (offline-first 0.48, queue 0.49). WoofPilot's Android outbox (`CloudSync`,
`OutboxRetryJob`) for the same idea on Android.

**Legend:** ✅ built · 🔜 planned · ❓ undecided (Erik). Server parts are 🔜. Rules marked "as today" describe what
iOS already does with Supabase, and stay the same.

## 1. The model

1. **The phone is the working copy** (as today). Everything stays visible and editable without a connection, also
   when the server is down. A failed or refused sync, an expired session or a server that's gone never deletes or
   hides anything on the phone.
2. **The server holds two things:** your **account copy** (your own bottles, photos, holders and tastings) and the
   **shared view** (what your groups share with you).
3. **Up:** your changes go up through a **queue per account** (section 3).
4. **Down:** the shared view comes down as a **snapshot per group** (section 5). Your own data comes down only on a
   new or empty phone (restore) and, 🔜, from your other devices (section 6).
5. **Online only, never queued** (as today): sign-in, create or join a group, make or revoke an invite code, start or
   stop a tasting evening, leave a group, choose the free group, start the trial month, the AI scan, delete the
   account. Offline, these show "needs a connection" and do nothing.

## 2. IDs and fields

- **The phone makes the IDs** (UUID v4) for bottles, tastings and photos (as today). Server IDs are the same IDs.
  After the move from Supabase every ID stays the same, so nothing on a phone needs renumbering.
- **The owner comes from the token, never from the body.** `user_id`, `created_by` and `added_by` in a request are
  ignored. The server fills them in from the signed-in account (`R-BOT-2`, `R-TAS-2`).
- Every synced row has:
  - `updated_at` from the server, in microseconds, set on every change;
  - `edited_at` from the phone: when the change was made on the phone (section 4).

  A deleted row is really removed; a small delete marker takes its place (section 7).

## 3. Up: the queue

### What waits, and in what order (as today, `CaskCore.SyncQueue`)

| Kind | What it sends | Endpoint |
|---|---|---|
| `deleteTasting` | delete one of my tastings | `DELETE /tastings/{id}` |
| `deleteBottle` | delete my bottle (my tastings of it go first) | `DELETE /bottles/{id}` |
| `leaveBottle` | take a group mate's bottle off my list | `DELETE /bottles/{id}/holders/me` |
| `bottle` | my bottle with its holders and photos; for a group mate's bottle only "on my list" | `PUT /bottles/{id}` (+ files, see below) or `PUT /bottles/{id}/holders/me` |
| `tasting` | one of my tastings (needs its bottle on the server) | `PUT /tastings/{id}` |

- Order per round: **deletions first, then bottles, then tastings**, and within a kind in the order they were added.
  A re-upload then never brings back something that was removed, and a tasting never arrives before its bottle.
- An item is in the queue **once**. A newer change of the same thing doesn't add a second item; the latest state is
  read from the phone when it's sent.
- Deleting replaces saving: deleting a tasting removes its waiting save. Deleting a bottle also removes the saves of
  its tastings.
- **One queue per account.** Changes made with account A never go up with account B. Signed out, the queue keeps
  filling and waits. Never signed in on this phone: nothing is queued ("Bewaar op mijn account" puts everything up
  in one go later).

### Every write can be sent again safely

- `PUT` creates the row or replaces it with the full new state. Sending the same `PUT` twice gives the same result.
- `DELETE` of something that's already gone answers `204`, the same as a fresh delete. A row I may not read also
  answers `204` (principle 4 of `01-rights.md`: it must look like a missing row).
- So after a lost answer (the connection dropped halfway), the phone simply sends the item again.

### Bottles: body, holders and photos in one item

`PUT /bottles/{id}` carries the full bottle (all fields of `R-BOT-3`, plus `visibility`), and:
- `holders`: the user IDs **I** set as holders ("Fles van"). The server adds the missing ones and removes the ones I
  added earlier that aren't in the list. Holders someone else added stay. A holder who isn't allowed (`R-HOL-2`, for
  example someone who left our last shared group) is **skipped, not refused**: the answer lists them in `ignored`.
  Otherwise one stale holder would block every later edit of the bottle.
- `labelPhoto`: `{sha256}` or `null`, and `photos`: a list of `{id, kind (back/box), text, sha256}`. The server
  deletes photos that are no longer in the list (rows and files), and its answer lists in `upload` the photos whose
  file it doesn't have yet or whose `sha256` changed.
- The phone then sends each of those with `PUT /bottles/{id}/photos/{photoId}/file` (or `…/label/file`): body is
  the JPEG, at most 5 MB (`R-FIL-3`). The server checks the `sha256`.
- The item is done only when the bottle and all files in `upload` are in. Interrupted halfway: the next round sends
  the `PUT` again and the server asks only for what's still missing.
- New: **a photo is sent once.** Today iOS uploads every photo again at each save of the bottle.

For a group mate's bottle, only `PUT /bottles/{id}/holders/me` ("Zet op mijn lijst") or its `DELETE` (`leaveBottle`).
Their bottle itself isn't mine to write (`R-BOT-3`).

### Tastings

`PUT /tastings/{id}`: score (2–20 half steps), nose, palate, finish, flavour words, price paid, tasted at, `group_id`
(empty = private), `edited_at`. The server checks `R-TAS-2`/`R-TAS-3`: a group I'm a member of, and a bottle I may
read. If the bottle isn't on the server yet, the answer is `422 bottle_unknown`. The phone then sends the bottle
first (normally the order already prevents this).

### Answers and what the phone does with them

Three outcomes, as in iOS (`complete`, `reject`, stop the round) and WoofPilot (`DONE`, `DROP`, `RETRY_LATER`):

| Answer | Outcome on the phone |
|---|---|
| `2xx` | **done**: take it out of the queue |
| `410 gone` (it was deleted, also from another device) | **done**: nothing left to send. The phone removes its own copy only on the next pull (section 6), never because of a write answer |
| `401` (token expired or revoked) | **stop the round, keep everything**. The app shows "Je bent afgemeld"; after signing in with **the same account** the queue goes on |
| `429` (too many requests) | **stop the round**, try again after `Retry-After` |
| `5xx`, timeout, no connection | **stop the round**, try again later (network back, app opened, next change) |
| `403`, `404`, `409`, `413`, `422` | **refused**: park this one item with the reason, go on with the rest (as today). Settings → Gegevens shows it with **Opnieuw proberen** and **Laten vallen**. Dropping it stops the sending only; the phone keeps its copy |

- Every refusal has a machine-readable code (`{"error": "bottle_locked", "message": "…"}`), so the app can show a
  clear text in its own language. Examples: `bottle_locked` (approved bottle, can't be changed), `not_a_member` (the
  tasting's group), `bottle_unknown`, `holder_not_allowed`, `photo_too_large`, `id_taken`, `invalid_field` (with
  the fields).
- `409 id_taken`: a `PUT` with an ID that belongs to someone else's row. It can only happen with a copied ID, never in
  normal use. (This answer shows that the ID exists. With random UUIDs that's acceptable.)
- **When the round runs** (as today): when the network comes back, when the app opens or comes to the front, and
  after each change. At most one round at a time. Android: also in the background with a `JobScheduler` job that
  runs when a network is up, with backoff (as WoofPilot's `OutboxRetryJob`).

## 4. Two devices, one account: who wins

Only you write your own rows (`R-BOT-3`, `R-TAS-3`), so a conflict is always between **your own devices**: for
example an edit made offline on the iPhone that arrives after a newer edit from the Android tablet.

- **The newest edit wins, by `edited_at`:** the moment of the edit on the phone, not the moment it reaches the
  server. A `PUT` whose `edited_at` is older than what the server has changes nothing, answers `200` with
  `"stale": true` and the server's current row, and counts as **done**.
- The server doesn't trust a phone clock blindly: an `edited_at` more than 5 minutes in the future is set to the
  server's time.
- A delete is final: a `PUT` on a deleted row answers `410` (section 3). The phone never makes a new row with an old
  ID.
- Fields aren't merged one by one: the whole row of the newest edit wins. For a journal that's enough.
- This replaces "last write wins by server time" in the plan (section 8), which would let an old offline edit
  overwrite a newer one.

## 5. Down: the shared view (groups)

What others share with you can also **disappear** for you: someone leaves a group, makes a tasting private, deletes
a bottle, or you're removed. A "changes since" feed would have to send "gone" for rows you can no longer read, and
that leaks IDs of rows that were never yours. So shared data comes down as **a complete snapshot per group**, and
the phone **replaces** its saved copy of that group with it.

- `GET /groups`: my groups with name, my role, members (ID, name, role, joined), the tasting evening
  (`tasting_started_at`, `tasting_ended_at`) and an `etag` per group.
- `GET /groups/{id}/snapshot`: `{group, tastings, bottles}`, everything of that group that I may read:
  - the tastings shared with it, with bottle name and taster name;
  - the bottles readable through the group (`R-BOT-1` d and e for its members), with photo manifests and, inside
    each bottle, the holders I may see (`R-HOL-1`).

  ✅ Built 30 Nov. The ETag leaves out the signed photo links (they change every second); the group's `etag` in
  `GET /groups` is the same value.
- **ETag:** the phone sends `If-None-Match` with the `etag` it has. Nothing changed → `304`, no body. So refreshing
  often costs almost nothing.
- A group missing from `GET /groups` (I left, or I was removed) → the phone deletes its saved copy of that group.
  **It never deletes my own data**: my own tastings that were shared there stay on the phone (they're private now,
  or deleted by `A-GRP-5` only if I chose that).
- When it refreshes (as today): when the app opens, when the Tasters tab or a group opens, after joining, and every
  few minutes during a tasting evening (`TastingEvening`, 12 hours). A failed refresh keeps the last snapshot
  (offline-first, 0.48) and shows "Geen verbinding met de server. Je ziet de laatst bewaarde gegevens."
- **Search** among bottles of others (the Flessen tab, `BottlesView.groups`) stays a live query:
  `GET /bottles?q=…`, at least 2 characters, at most 50 results, only bottles I may read (`R-BOT-1`). Offline:
  only the saved snapshots.
- **Size:** a snapshot of a group with a few thousand tastings is a few hundred KB, fine for now. If groups grow much
  bigger, the snapshot gets pages (🔜 later, same rules).

## 6. Down: your own data

**Restore** ("Haal op van mijn account", as today; automatic on a phone without bottles):
`GET /me/data` gives all my own bottles (with holders and photo manifests), the group mates' bottles on my list, and
my tastings, in pages. The phone **only adds what's missing; what's on the phone wins** (`AccountRestore`, 0.50).
Photo files come with signed URLs (section 8).

**From your other devices** (✅ decided, ✅ built 30 Nov): `GET /me/changes?since=<cursor>` gives my own rows that changed after the cursor,
deleted ones included (as `{type, id, deleted: true}`), and a new cursor, in pages (`more: true` → ask again with the
new cursor). These rows are all mine, so nothing leaks. (✅ built in the core, 30 Nov: `SyncTable`, `ChangeFeed`.)
- **The cursor is exact:** the server's `updated_at` and the ID of the last row handed out. Nothing comes twice, and
  every page moves on.
- **Only changes at least 2 seconds old are handed out** (`settleSeconds`). A write that commits a moment after a
  later one can then never be skipped. Your other device sees an edit at the earliest 2 seconds after it was stored.
  This replaces the first idea, "the cursor with a 2-second overlap": with pages, an overlap could hand out the same
  page forever when more than one page of rows was stored within 2 seconds, for example after "Bewaar op mijn
  account".
- On the phone: a server row wins unless its `edited_at` is **older** than the phone's copy, **except while a change
  for that row is still in the queue**. Then the phone waits until it's sent, and section 4 decides. An **equal**
  `edited_at` takes the server's row: the server also changes rows without an edit, and those come through the
  feed with the old `edited_at` (leaving a group with `keepAsPrivate` makes my tastings in it private). Found in the
  Android test of 1 Dec; iOS needs the same rule.
- A cursor older than the delete markers' retention (section 7) → `410 reset_required` → the phone does a restore.
- An uploaded photo moves its bottle in the feed, so the other device fetches the file.
- 🔜 Not yet in the feed: putting **someone else's** bottle on my list (or off it). Until then the other device sees it
  after a restore.
- ✅ **Decided 29 Nov (Dirk): yes**, an edit on one device shows up on your other devices (iPhone and Android, or
  two phones on the same account). Today iOS only restores on an empty phone; both apps now pull `/me/changes` at
  the same moments as the group snapshots (section 5).

## 7. Deleting, and what the server keeps

- A deleted bottle, tasting or photo is **removed from its table right away** (GDPR), files included. In its place
  a **delete marker** goes into one shared table (`sync_tombstones`): only the type, the ID, the owner and the time.
- Markers are kept **180 days** (`tombstoneDays`), then removed by the nightly `php spark webweaver:cleanup`. They're
  only there so your other devices learn about the delete (section 6).
- A save of a deleted ID answers `410 gone`: a delete is final (section 4).
- Deleting your account (`A-ACC-1`) removes everything, markers included, except what others still use: a bottle
  others tasted or have on their list stays for them with its photos, until nobody uses it (`A-BOT-6`).
- What others share disappears for you through the snapshots (section 5), without markers.

## 8. Photos down

- Every bottle and photo in an answer carries a manifest entry `{id, kind, sha256}` and a **signed URL**, valid for 1
  hour (`R-FIL-1`). The phone caches files by `sha256`, so an unchanged photo is never downloaded twice (today:
  cached by path).
- An expired URL answers `403`. The phone asks for the bottle again (or its snapshot) and gets fresh URLs.

## 9. Limits

| What | Limit |
|---|---|
| Writes (`PUT`, `DELETE`) | 120 per minute per account |
| Photo files | 30 per minute per account, JPEG, at most 5 MB, 1200 px on the long side from the phone (0.55) |
| Snapshot and changes | 60 per minute per account |
| Search | 30 per minute per account |

At the limit: `429` with `Retry-After`, and the phone waits (section 3). The numbers are a start, set in the server's
config, and change after we see real use.

## 10. Built on each platform

| Part | iOS | Android |
|---|---|---|
| Queue logic (kinds, order, refusals) | ✅ `CaskCore.SyncQueue`, stays; only the transport changes (`AccountSync`, `AutoSync`) | ✅ 1 Dec: `core/SyncQueue.kt` with `SyncQueueTest` mirroring `SyncQueueTests`; stored as JSON per account (`files/accounts/<id>/data.json`, like WoofPilot's `CloudSync`) |
| Sending in the background | ✅ on network back, app opened, each change | ✅ 1 Dec: the same, plus `SyncJob` (`JobScheduler`, any network, exponential backoff from 30 s, survives a restart) |
| Photos once (`sha256`) | 🔜 new | ✅ 1 Dec: kept by `sha256` in `files/photos/`, sent only when `upload` asks, downloaded once |
| Snapshots with ETag | 🔜 replaces the full `select` of shared tastings | ✅ 1 Dec: kept in `groups.json`, not asked when `GET /groups` has the same `etag` |
| Restore | ✅ stays, new endpoint | ✅ 1 Dec: automatic once per account on the phone |
| Changes from other devices (section 6) | 🔜 new | ✅ 1 Dec |

Android (1 Dec): checked on the emulator against the Docker server: restore on an empty phone; a cold start with no
network and the server stopped; a new bottle with label photo, a tasting and a delete saved offline; the app killed,
then the network back → the job sent all three (photo included) without the app being opened; an edit from a second
session arrived through `/me/changes`; a tasting shared with a group left meanwhile → `403 not_a_member`, parked in
Settings → Gegevens, dropped, the phone kept its copy.

## 11. Tests

Server, per rule above:
- every write twice gives the same result;
- delete of a missing row and of an unreadable row both answer `204`;
- `edited_at` ordering, including a stale write and a time in the future;
- `410` after a delete;
- holders skipped instead of refused;
- photo upload asked only when missing or changed, and a wrong `sha256` refused;
- a snapshot holds only readable rows, with `304` on the same `etag`;
- leaving a group removes it from `GET /groups`;
- `/me/changes` in pages: nothing twice, nothing skipped, fresh changes only after 2 seconds, and `reset_required`
  after the retention;
- markers removed after 180 days and on account deletion.

Apps: queue unit tests (order, single item, refuse, retry, drop, per account), and the offline check of iOS 0.48
(airplane mode, restart, new score, network back → on the server) on both platforms, and with the server stopped.
