# Cask & Label – server API specs

Source of truth for the Cask & Label API (`https://cask-and-label-api.webweaver.be/v1`), its rights and its sync
rules. The server code lives in `server/` of this repo. The app's own behaviour spec stays in the iOS repo
(`docs/spec/`).

Plan and decisions: `Dropbox/Woofpilot/decisions/2026-11-28-webweaver-api-plan.md`.

**A copy of this folder** is in `Dropbox/Woofpilot/other-business-ideas/Cask-and-Label/server-api/`, written by
`scripts/sync-spec-to-dropbox.sh`. Only edit the files here; the copy is overwritten on each sync.

**Legend:** ✅ built · 🔜 planned · ❓ undecided.

| File | What | State |
|---|---|---|
| `01-rights.md` | Per table and action: who may read, create, change, delete (from the 36 RLS policies and 13 functions in Supabase), Premium limits, gaps fixed | draft 29 Nov, questions answered |
| `02-api.md` | The API contract: conventions, sign-in, account, groups, bottles, tastings, files, Premium and AI scan, errors | draft 29 Nov |
| `03-sync.md` | Sync rules: queue, safe resends, who wins between devices, group snapshots, restore, delete markers, limits | draft 29 Nov, question answered |
| `04-ios-changes.md` | What changes in the iOS app (per file), Premium on the server, the switch step by step, docs to update, estimate | draft 29 Nov, for Erik |
| `openapi.json` | Generated from `server/openapi/`, never edited by hand | 🔜 |
