# 01 – Rights: who may do what

Who may read, create, change and delete each kind of data in the Cask & Label API, and what each action checks. This
is the base for the server's visibility layer and for the isolation tests.

**Source:** the 12 Supabase migrations in the iOS repo (`supabase/migrations/`, up to `20261121100000`): 36 RLS
policies (30 on tables, 6 on photo storage), the column-level grants, and 13 database functions (4 helpers, 8 actions,
1 trigger). Also the free/Premium limits in `Sources/CaskCore/Premium.swift`, which today are checked only on the
phone. Each rule below names where it comes from, so the port can be checked line by line.

**Legend:** ✅ built · 🔜 planned · ❓ undecided (Erik). Everything in this file is 🔜 until the server is built.

## 1. Principles

1. **The server decides.** Every rule here is checked on the server for every request. What the app shows or hides
   is only for display. Anything the phone says can be faked.
2. **The hard rule:** nothing from group A is ever readable by someone who is only in group B. You see all your own
   data across all your groups.
3. **One visibility layer.** All reads and writes of the tables below go through one service (`Visibility`), which
   implements the helpers of section 3. Controllers never write their own `WHERE` for these tables.
4. **Not found = not allowed = `404`.** A row you may not read answers exactly like a row that doesn't exist, so
   nobody can test whether an ID exists. A row you may read but not change answers `403`.
5. **IDs are UUIDs** and usually made by the phone (offline-first, see `03-sync.md`). A UUID is not a secret: it
   leaks through invites, paths, logs and former members. It never replaces a rights check.
6. **Signed in by default.** Every endpoint needs a valid token, except sign-up/sign-in, password reset and the
   release check (`R-REL-1`).
7. **Every rule has an ID** (`R-…`) and at least one test that names it. A test over all routes fails when a route that
   touches the tables below has no isolation test (the "route-guard test").
8. **Only what an app uses gets an endpoint.** Rights that Supabase allowed but no app uses (section 7) are written
   down here so they come back unchanged, but get no endpoint yet. Less surface, less to secure.

## 2. Who's who

| Term | Meaning |
|---|---|
| **me** | the signed-in account making the request |
| **member of G** | has a row in `group_members` for group G (any role) |
| **admin of G** | member of G with role `admin` |
| **co-member of U** | shares at least one group with user U (any group, any role) |
| **own group** | a group where I'm admin (that's how `Premium.freeOwnGroups` counts) |
| **catalog admin** | listed in `catalog_admins` (Erik). Set only directly in the database, never through the API |
| **anonymous** | no valid token |

## 3. Helpers (the visibility layer)

From the four `private.*` helper functions (initial schema, moved by `20261103000000`), plus one that replaces the
"may read this bottle" subqueries.

| Helper | True when | From |
|---|---|---|
| `isMember(G)` | I'm a member of G | `is_group_member` |
| `isAdmin(G)` | I'm admin of G | `is_group_admin` |
| `sharesGroupWith(U)` | I share at least one group with U | `shares_group_with` |
| `isCatalogAdmin()` | I'm in `catalog_admins` | `is_catalog_admin` |
| `canReadBottle(B)` | `R-BOT-1` holds for B | the `exists (select … from bottles)` subqueries in the photo, holder and storage policies |

Each helper is also available as a SQL fragment for lists (for example "all tastings I may read"), so a list and a
single read can never disagree. Both forms get the same tests.

✅ Built 30 Nov: `server/app/Libraries/Visibility.php`. The helpers above, a scoped query per table for the read rules
of §4 (`profiles()`, `groups()`, `members()`, `invites()`, `bottles()`, `bottlePhotos()`, `holders()`, `tastings()`),
and the write rules (`canChangeBottle`, `canDeleteBottle`, `canAddHolder`, `canRemoveHolder`,
`tastingPlacementError`, `canChangeTasting`). Single checks run the list's query for one id. Tested against the cast
of §9 (`tests/feature/VisibilityTest.php`); the tests over HTTP follow with the endpoints.

## 4. Tables

### profiles

| ID | Action | Who | From |
|---|---|---|---|
| R-PRO-1 | read | me, or a co-member of that profile | `read own or co-member profile` |
| R-PRO-2 | create | only my own profile (`id` = me) | `create own profile` |
| R-PRO-3 | change | only my own profile; fields: `display_name` (1–40 characters) | `update own profile` |
| R-PRO-4 | delete | only through account deletion (`A-ACC-1`); no separate endpoint | `delete own profile` (the app never used it on its own) |

Fields: `display_name`, `adult_confirmed_at` (set once, at creation). 🔜 New field `free_group_id` (`P-3`).

### groups

| ID | Action | Who | From |
|---|---|---|---|
| R-GRP-1 | read | members of the group | `members read group` |
| R-GRP-2 | create | only through `A-GRP-1` (I become its first admin) | `create_group` |
| R-GRP-3 | rename | admins of the group; field: `name` (1–60 characters) only | `admins rename group`, column grant `update (name)`. Not used by the apps (section 7) |
| R-GRP-4 | delete | nobody directly; a group disappears when its last member leaves (`A-GRP-6`) | trigger `after_member_removed` |

Fields `tasting_started_at` and `tasting_ended_at` change only through `A-EVE-1` and `A-EVE-2`.

### group_members

| ID | Action | Who | From |
|---|---|---|---|
| R-MEM-1 | read | members of the same group (with each member's `display_name`) | `members read members` |
| R-MEM-2 | create | only through `A-GRP-1` (creator) or `A-INV-3` (joining with a code) | `create_group`, `accept_invite` |
| R-MEM-3 | change role | admins of the group; field: `role` only (`admin`/`member`), never `group_id` or `user_id` | `admins change roles`, column grant `update (role)`. Not used by the apps (section 7) |
| R-MEM-4 | remove someone else | admins of the group, never themselves (they leave with `A-GRP-5`); the removed member's tastings in the group become private (`G-7`) | `admins remove others`. Not used by the apps (section 7) |
| R-MEM-5 | remove myself | only through `A-GRP-5` (leave) or `A-ACC-1` (delete account) | `leave_group`, `delete_account` |

### group_invites

| ID | Action | Who | From |
|---|---|---|---|
| R-INV-1 | read | admins of the group | `admins read invites` |
| R-INV-2 | create | only through `A-INV-1` | `create_invite` (policy `admins create invites` was only for the old token invites) |
| R-INV-3 | revoke | admins of the group; fields: `revoked_at` (and `expires_at`) only | `admins revoke invites`, column grant `update (expires_at, revoked_at)` |
| R-INV-4 | delete | nobody; invites go with their group | `on delete cascade` |

### bottles

| ID | Action | Who | From |
|---|---|---|---|
| R-BOT-1 | read | any one of: (a) `status` = `approved`; (b) I created it; (c) I'm a catalog admin; (d) a tasting of it is in a group I'm a member of; (e) `visibility` = `groups` and I'm a co-member of its creator | `read approved, own, admin or tasted in my group` (a–d), `read bottles shared with my groups` (e) |
| R-BOT-2 | create | anyone signed in; always `created_by` = me and `status` = `pending` (the server sets both, whatever the phone sends) | `submit bottle` |
| R-BOT-3 | change | the creator while it's `pending`; `status` and `created_by` can't be changed this way | `edit own pending bottle` |
| R-BOT-4 | change (catalog) | catalog admins: any field, including `status` | `catalog admin edits bottles`. No endpoint yet (section 7) |
| R-BOT-5 | delete | the creator while it's `pending`, and only if no tasting of it is left (the apps delete my own tastings of it first; tastings of others block it). Photos and holders go with it | `delete own pending bottle` (`20261107100000`); `tastings.bottle_id` is `on delete restrict` |

Fields as in the migrations (initial schema, `20261102200000`, `20261103100000`, `20261107200000`): name, brand,
distillery, kind, country, region, age, vintage, abv, volume, cask types and details, features, peated, description,
flavour profile (one of Drankdozijn's four) and words, label photo, guide price, external IDs, barcode, label text,
place, founded, owner, website, article URL, sources, `visibility` (`private` / `groups`, default `groups`).

Read (d) and (e) are the two ways a bottle reaches a group:
- **(d)** someone shares a *tasting* of it with that group;
- **(e)** its creator leaves `visibility` on `groups`. Then it's visible to everyone who shares *any* group with the
  creator, also without a tasting. This is per person, not per group: that's how the Flessen tab works since 0.39.

### bottle_photos (back label and box; the front label is `bottles.label_photo_path`)

| ID | Action | Who | From |
|---|---|---|---|
| R-PHO-1 | read | whoever may read the bottle (`canReadBottle`) | `read photos of readable bottles` |
| R-PHO-2 | create, change, delete | the creator of the bottle while it's `pending` | `submitter manages photos of own pending bottle` |

### Photo files

In Supabase these are Storage objects under `<user-id>/<bottle-id>/<photo-id>.jpg`, with their own 5 policies. On our
server the file belongs to a bottle or photo row, and the rights follow that row.

| ID | Action | Who | From |
|---|---|---|---|
| R-FIL-1 | read (signed URL, valid a limited time) | whoever may read the bottle the file belongs to | `read photos of readable bottles` (storage) |
| R-FIL-2 | upload, replace, delete | the creator of the bottle while it's `pending`; the **server picks the path**, never the phone | `upload into own folder`, `replace in own folder`, `delete in own folder`; see gap `G-4` |
| R-FIL-3 | limits | JPEG only, at most 5 MB | bucket `bottle-photos` (`file_size_limit`, `allowed_mime_types`) |

The policy `read own folder` (`20261103110000`) existed only because a Storage upsert has to read the file it replaces.
Our server doesn't need it: replacing is covered by `R-FIL-2`.

### bottle_holders ("Fles van")

| ID | Action | Who | From |
|---|---|---|---|
| R-HOL-1 | read | only for bottles I may read, and then if: I'm the holder, I added it, or I'm a co-member of the holder | `read holders` |
| R-HOL-2 | add | `added_by` = me; I may read the bottle; and the holder is me or a co-member of mine | `add yourself or a group mate` |
| R-HOL-3 | remove | whoever added it, or the holder | `remove by adder or holder` |

### tastings ("scores" in the app)

| ID | Action | Who | From |
|---|---|---|---|
| R-TAS-1 | read | mine, or shared with a group I'm a member of | `read own or my group's tastings` |
| R-TAS-2 | create | always `user_id` = me; `group_id` empty (private) or a group I'm a member of; 🔜 and I may read the bottle (gap `G-3`) | `add own tasting` |
| R-TAS-3 | change | only my own; moving it to another group needs membership of that group (or empty = private); `user_id` can't change | `edit own tasting` |
| R-TAS-4 | delete | only my own | `delete own tasting` |

Score: 2–20 half steps (1–10 stars with halves). Also nose, palate, finish, flavour words, price paid, photo, tasted at.

### app_releases (update check)

| ID | Action | Who | From |
|---|---|---|---|
| R-REL-1 | read | everyone, also without signing in | `anyone reads releases` |
| R-REL-2 | change | nobody through the API; set directly in the database (or by the deploy script) | no write policies |

### catalog_admins

| ID | Action | Who | From |
|---|---|---|---|
| R-CAD-1 | anything | nobody through the API. Only `isCatalogAdmin()` reads it | no policies, `revoke all` |

## 5. Actions

Each action runs in **one database transaction**, with the checks at the start. These replace the `security definer`
functions.

| ID | Action | Checks and effect | From |
|---|---|---|---|
| A-GRP-1 | create a group | signed in; 🔜 **`P-1`** (free: 1 own group). Creates the group with me as admin | `create_group` |
| A-INV-1 | create an invite code | I'm admin of the group; 🔜 **`P-2`** (free: only in the free group). New 6-character code from `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (no I, O, 0, 1), unique, made with a cryptographic random source (gap `G-5`) | `create_invite` |
| A-INV-2 | revoke a code | `R-INV-3`; sets `revoked_at` | `admins revoke invites` |
| A-INV-3 | join with a code | signed in; the code is cleaned (upper case, only letters and digits) and must exist, not be revoked, not be expired (`G-6`: 30 days after it was made, configurable). Joining twice changes nothing. Joining is always free (no Premium check). 🔜 Rate limited (gap `G-6`). An unknown, revoked and expired code all answer the same | `accept_invite_code` → `accept_invite` |
| A-GRP-5 | leave a group | I'm a member. My tastings in that group become private (`keepAsPrivate` = true) or are deleted (false). Then `A-GRP-6` | `leave_group` |
| A-GRP-6 | after any membership ends (leaving, removal, account deletion) | if nobody is left, the group is deleted (its invites go with it). If members are left but no admin, the member who joined first becomes admin (ties: lowest user ID) | trigger `after_member_removed` |
| A-BOT-6 | after a tasting or holder goes | a bottle without creator (its account was deleted), still `pending`, with no tastings and on nobody's list goes with its photos. Catalog bottles (`approved`) stay. Checked right after each tasting delete and "off my list", and nightly by `php spark cask:cleanup` | new (30 Nov) |
| A-EVE-1 | start a tasting evening | I'm a member. Sets `tasting_started_at` = now, clears `tasting_ended_at`. The evening counts as running for 12 hours (the apps compute that) | `start_tasting` |
| A-EVE-2 | stop the tasting evening | I'm a member. Sets `tasting_ended_at` = now, only if an evening was started | `stop_tasting` |
| A-ACC-1 | delete my account | signed in. In this order: my tastings; my own `pending` bottles that nobody else uses (no tastings, on nobody else's list), with their photos; my list ("Fles van"); my memberships (each triggers `A-GRP-6`); my profile; my login and tokens. ✅ **Decided 30 Nov (Dirk): shared bottles keep their photos.** A bottle that others tasted or have on their list stays for them, with `created_by` emptied and its photos kept; once nobody tastes or holds it any more it goes, photos included (`A-BOT-6`). Same for invites I made: they stay with `created_by` emptied. 🔜 Revoke my Apple sign-in token at Apple (Apple requires it). 🔜 Run as a background job after the request, as WoofPilot does (`AccountDeletion`) | `delete_account` |

## 6. Free and Premium (new: checked on the server)

On Supabase, these limits existed only in the app (`CaskCore.Premium`). From now on the server checks them. The
numbers stay in one place per platform, and the server's values win.

| ID | Rule | Value | From |
|---|---|---|---|
| P-0 | **Premium** = an active App Store or Google Play subscription (checked by the server with Apple or Google, see `02-api.md`), or a running trial month (`P-5`) | | `Premium.status` |
| P-1 | Without Premium: at most **1 own group** (admin). A second needs Premium. Joining other groups with a code is always free | `freeOwnGroups = 1` | `Premium.canCreateGroup` |
| P-2 | Without Premium: new invite codes only in my **free group**. The free group is the one I chose (`P-3`) while I'm still its admin, otherwise my oldest own group. Codes made earlier keep working, and members already in a group keep everything | | `Premium.freeGroup`, `canInvite` |
| P-3 | I may choose my free group **once**, only without Premium, only among my own groups, only when I have more than one, and not the one that's already free by default. 🔜 Stored on the server (`profiles.free_group_id`), not on the phone | | `Premium.canChooseFreeGroup` |
| P-4 | **AI label scan:** only with Premium (or trial), and at most **30 per day** per account | `aiScansPerDayLimit = 30` | `Premium.canUseAIScan` |
| P-5 | **Trial month:** 30 days, started by me, **once per account**. 🔜 Stored on the server (start time per account), not in the iPhone keychain. ✅ Decided 29 Nov (Dirk): keep it simple, a second account on the same phone gets its own trial (replaces "one per iPhone") | `trialDays = 30` | `Premium.canStartTrial`, `TrialKeychain` |
| P-6 | Patterns and suggestions in Insights are Premium | | `Premium.Insight` |

`P-6` is computed on the phone from the phone's own data and costs the server nothing. It stays an app check: faking
it only unlocks a screen. All other `P-` rules are checked on the server.

## 7. In Supabase, but no endpoint yet

Allowed by the current rules but not used by the iOS or Android app (checked in the iOS code: no calls). Kept here so
the rights come back unchanged when a screen needs them.

| What | Rule | Why not now |
|---|---|---|
| Rename a group | `R-GRP-3` | no screen |
| Change a member's role | `R-MEM-3` | no screen |
| Remove another member | `R-MEM-4` | no screen. That member's tastings become private (gap `G-7`) |
| Catalog review (approve/reject bottles, `bottle_proposals`) | `R-BOT-4`, the 3 `bottle_proposals` policies | the table exists but no app uses it. Review is done directly in the database by Erik. 🔜 Comes back with a review screen |
| Join with an invite token (UUID link) | `accept_invite(uuid)`, `admins create invites` | replaced by codes in 0.28; never ported |

## 8. Gaps in the Supabase rules, fixed on the new server

Found while porting. None of them breaks the hard rule in practice today, because all of them need an ID the attacker
doesn't have. But on the new server they're closed, each with its own test.

| ID | Gap | Fix |
|---|---|---|
| G-1 | Premium limits (`P-1` to `P-5`) only on the phone: a modified app can make unlimited own groups, invite everywhere, and use the AI scan for free | checked on the server (section 6) |
| G-2 | The trial month lives in the iPhone keychain, so the server can't know it | stored per account on the server (`P-5`) |
| G-3 | `add own tasting` doesn't check that I may read the bottle. With the UUID of someone else's private bottle, I could share a tasting of it with my group, and the bottle becomes readable for the group (`R-BOT-1` d) | `R-TAS-2` and `R-TAS-3` require `canReadBottle` |
| G-4 | Storage lets me upload into `<me>/<any-bottle-id>/…`, and that file is then readable by everyone who may read that bottle. So I can attach a photo to someone else's bottle | the server picks the path and only accepts files for bottles in `R-FIL-2` |
| G-5 | Invite codes use PostgreSQL `random()`, which is not cryptographic | `random_int()` in PHP |
| G-6 | No limit on trying invite codes (32⁶ ≈ 1 billion codes, but many valid ones once there are many groups), and codes never expire | rate limit per account and per IP, like WoofPilot's `ThrottleFilter`. ✅ Decided 29 Nov (Dirk): codes **expire 30 days** after they were made (`expires_at`), configurable in the server's config (`inviteCodeDays`). Codes from Supabase get `expires_at` = migration day + 30 days |
| G-7 | When an admin removes a member (`R-MEM-4`), that member's tastings stay in the group, still visible to its members | ✅ Decided 29 Nov (Dirk), for now: they **become private**, as when leaving with `keepAsPrivate`. May be revisited once removing gets a screen |

## 9. Tests

The 72 pgTAP tests (`supabase/tests/rls_isolation.test.sql`) become PHPUnit feature tests over HTTP, with the same
cast and data, so each old test has a clear new counterpart:

- **alice**: admin of A · **bob**: member of A and B · **carol**: admin of B · **dave**: no group, joins B with a code
- tastings t1 alice/A, t2 bob/A, t3 carol/B, t4 carol/private, t5 bob/B; bottles f1 (approved), f2 (carol's pending,
  tasted only in B, with photos), f3 (carol's, untasted, deletable), f4 (alice's, shared with her groups), f5
  (alice's private), f6 (carol's, shared with her groups), d1 (bob's untasted proposal)

| Area | Old tests | Rules |
|---|---|---|
| Anonymous gets nothing, except releases | 6 | principle 6, R-REL-1, R-REL-2 |
| catalog_admins not readable | 1 | R-CAD-1 |
| alice (A only) sees nothing of B: group, members, invites, bottle f2, its photos and file, carol's profile | ~15 | R-GRP-1, R-MEM-1, R-INV-1, R-BOT-1, R-PHO-1, R-FIL-1, R-PRO-1 |
| Writes outside your rights fail (tasting in a group you're not in, someone else's profile, rights you don't have) | ~10 | R-TAS-2, R-TAS-3, R-PRO-3, R-MEM-3/4, R-INV-3 |
| bob (A and B) sees both, holders, evening start/stop, shared and private bottles | ~12 | R-BOT-1 (d, e), R-HOL-1/2, A-EVE-1/2 |
| carol: invites, codes, deleting bottles | ~10 | A-INV-1/2/3, R-BOT-5 |
| Leaving, joining, last admin, empty group | ~10 | A-GRP-5, A-GRP-6, A-INV-3 |
| Account deletion | ~8 | A-ACC-1 |

New tests, beyond the 72:
- every `P-` rule, with and without Premium, during and after the trial;
- every gap `G-1` to `G-6`;
- `404` for a row that exists but isn't yours, answering exactly like a missing row (principle 4);
- lists and single reads agree (section 3);
- the route-guard test (principle 7).
