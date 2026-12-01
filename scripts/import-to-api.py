#!/usr/bin/env python3
"""
One-off import of a Supabase export (scripts/export-supabase.py) into our own Cask & Label API, as YOUR new account.

It signs in to the API (e-mail + password, asked without echo; the account must exist and have its address
confirmed) and sends everything through the normal endpoints, like the app's queue does (docs/spec/03-sync.md §3):
  1. the profile (only if the account has none yet);
  2. your own bottles: PUT /bottles/{id} with the same ids, you as holder if you were one, the label and back/box
     photos announced by SHA-256 and uploaded only when the server asks for them;
  3. your tastings: PUT /tastings/{id} with the same ids, **private** (groups don't come along: group mates
     re-share once they're on the new API).

Every write can be sent again safely (same ids, editedAt = the row's Supabase created_at), so running it twice gives
the same result, and it can later be run against production.

Not imported, and listed at the end:
  - bottles of others that you tasted or had on your list: they're theirs to bring along (importing them would make
    you their creator). Your tastings of them are skipped too, unless --adopt-others-bottles makes them your own
    pending bottles (only if those people will never import theirs).
  - photos attached to tastings (the API has no tasting photos).

Usage: python3 scripts/import-to-api.py <export folder> --target test|prod|local [--email ...] [--dry-run]
"""
import argparse
import datetime
import getpass
import hashlib
import json
import pathlib
import sys
import urllib.error
import urllib.request

TARGETS = {
    "local": "http://localhost:8091/v1/",
    "test": "https://cask-and-label-api-test.webweaver.be/v1/",
    "prod": "https://cask-and-label-api.webweaver.be/v1/",
}

BOTTLE_FIELDS = {
    "name": "name", "brand": "brand", "distillery": "distillery", "kind": "kind", "country": "country",
    "region": "region", "age_years": "ageYears", "vintage": "vintage", "abv": "abv", "volume_cl": "volumeCl",
    "cask_types": "caskTypes", "cask_details": "caskDetails", "features": "features", "peated": "peated",
    "flavor_profile": "flavorProfile", "flavor_words": "flavorWords", "description": "description",
    "barcode": "barcode", "label_text": "labelText", "place": "place", "founded": "founded", "owner": "owner",
    "website": "website", "article_url": "articleUrl", "sources": "sources", "visibility": "visibility",
}
LISTS = {"caskTypes", "caskDetails", "features", "flavorWords", "sources"}


class ApiError(Exception):
    def __init__(self, status, body):
        self.status = status
        try:
            parsed = json.loads(body)
        except ValueError:
            parsed = {}
        self.code = parsed.get("error", f"http_{status}")
        self.fields = parsed.get("fields")
        super().__init__(f"{status} {self.code}: {parsed.get('message', body[:200])}" + (f" {self.fields}" if self.fields else ""))


class Api:
    def __init__(self, base):
        self.base = base
        self.token = None

    def call(self, method, path, body=None, jpeg=None):
        headers = {"Accept": "application/json", "Accept-Language": "nl-BE", "X-Client": "import-script/1"}
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        data = None
        if jpeg is not None:
            data = jpeg
            headers["Content-Type"] = "image/jpeg"
            headers["X-Content-SHA256"] = hashlib.sha256(jpeg).hexdigest()
        elif body is not None or method in ("POST", "PUT"):
            data = json.dumps(body if body is not None else {}).encode()
            headers["Content-Type"] = "application/json"
        req = urllib.request.Request(self.base + path, data=data, headers=headers, method=method)
        try:
            with urllib.request.urlopen(req, timeout=60) as resp:
                content = resp.read()
                return json.loads(content) if content else None
        except urllib.error.HTTPError as e:
            raise ApiError(e.code, e.read().decode(errors="replace"))


def iso_ms(value):
    """Supabase's timestamptz (microseconds, +00:00) as the API wants it: UTC with milliseconds."""
    t = datetime.datetime.fromisoformat(value.replace("Z", "+00:00")).astimezone(datetime.timezone.utc)
    return t.strftime("%Y-%m-%dT%H:%M:%S.") + f"{t.microsecond // 1000:03d}Z"


def bottle_body(row, me_holder, label_sha, photos, my_new_id):
    body = {}
    for column, field in BOTTLE_FIELDS.items():
        if column in row:
            value = row[column]
            if field in LISTS and value is None:
                value = []
            body[field] = value
    body.setdefault("visibility", "groups")
    body["holders"] = [my_new_id] if me_holder else []
    body["labelPhoto"] = {"sha256": label_sha} if label_sha else None
    body["photos"] = photos
    body["editedAt"] = iso_ms(row["created_at"])
    return body


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("folder", type=pathlib.Path)
    parser.add_argument("--target", choices=TARGETS, required=True)
    parser.add_argument("--email")
    parser.add_argument("--dry-run", action="store_true", help="show what would be sent, send nothing")
    parser.add_argument("--adopt-others-bottles", action="store_true")
    args = parser.parse_args()

    if not args.dry_run and not sys.stdin.isatty():
        sys.exit("This asks for your password: run it in a normal terminal (not with ! in Claude Code).")
    export = json.loads((args.folder / "export.json").read_text())
    old_uid = export["user"]["id"]
    files = export["files"]

    def file_bytes(path):
        local = files.get(path)
        return (args.folder / local).read_bytes() if local else None

    own = [b for b in export["bottles"] if b.get("created_by") == old_uid]
    others = [b for b in export["bottles"] if b.get("created_by") != old_uid]
    if args.adopt_others_bottles:
        own, others = own + others, []
    other_ids = {b["id"] for b in others}
    held = {h["bottle_id"] for h in export["holders"] if h["user_id"] == old_uid}
    photos_by_bottle = {}
    for p in export["bottlePhotos"]:
        photos_by_bottle.setdefault(p["bottle_id"], []).append(p)
    tastings = [t for t in export["tastings"] if t["bottle_id"] not in other_ids]
    skipped_tastings = [t for t in export["tastings"] if t["bottle_id"] in other_ids]

    print(f"Export of {export['user']['email']} ({export['exportedAt'][:16]}) → {args.target} ({TARGETS[args.target]})")
    print(f"  {len(own)} bottles, {len(tastings)} tastings to import"
          + (f"; {len(others)} bottles of others and {len(skipped_tastings)} tastings of them skipped" if others else ""))
    if args.dry_run:
        for b in own:
            print(f"  bottle  {b['id']}  {b['name']}" + ("  +label" if b.get("label_photo_path") else ""))
        for t in tastings:
            print(f"  tasting {t['id']}  {t['tasted_at'][:10]}  score {t['score_half_steps'] / 2:g}")
        print("Dry run: nothing sent.")
        return
    if args.target == "prod" and input("Import into PRODUCTION? [y/N] ").strip().lower() != "y":
        sys.exit("Stopped.")

    api = Api(TARGETS[args.target])
    email = args.email or input("E-mail (new Cask & Label account): ").strip()
    try:
        session = api.call("POST", "auth/login", {"email": email, "password": getpass.getpass("Password (not shown): "),
                                                  "deviceName": "import-script"})
    except ApiError as e:
        if e.code == "invalid_credentials":
            sys.exit("Sign-in refused: no account with this address on this API yet, or a wrong password. Make the "
                     "account in the app first (and confirm its address), then run this again.")
        sys.exit(f"Sign-in failed: {e}")
    except OSError as e:
        sys.exit(f"Can't reach {TARGETS[args.target]}: {e}")
    api.token = session["token"]
    problems = []
    try:
        me = api.call("GET", "me")
        if not me["user"]["verified"]:
            sys.exit("This account hasn't confirmed its address yet: do that in the app first.")
        my_id = me["user"]["id"]
        if me.get("profile") is None and export.get("profile"):
            p = export["profile"]
            api.call("PUT", "me/profile", {"displayName": p["display_name"], "adultConfirmedAt": iso_ms(p["adult_confirmed_at"])})
            print(f"  profile made: {p['display_name']}")

        done_bottles = uploads = 0
        for b in own:
            label = file_bytes(b.get("label_photo_path")) if b.get("label_photo_path") else None
            extras, extra_bytes = [], {}
            for p in photos_by_bottle.get(b["id"], []):
                content = file_bytes(p["storage_path"])
                if content is None:
                    problems.append(f"bottle {b['name']}: {p['kind']} photo file missing in the export")
                    continue
                extras.append({"id": p["id"], "kind": p["kind"], "text": p.get("text"), "sha256": hashlib.sha256(content).hexdigest()})
                extra_bytes[p["id"]] = content
            if b.get("label_photo_path") and label is None:
                problems.append(f"bottle {b['name']}: label photo file missing in the export")
            body = bottle_body(b, b["id"] in held or b.get("created_by") == old_uid,
                               hashlib.sha256(label).hexdigest() if label else None, extras, my_id)
            try:
                answer = api.call("PUT", f"bottles/{b['id']}", body)
                for what in answer.get("upload", []):
                    if what == "label":
                        api.call("PUT", f"bottles/{b['id']}/label/file", jpeg=label)
                    else:
                        api.call("PUT", f"bottles/{b['id']}/photos/{what}/file", jpeg=extra_bytes[what])
                    uploads += 1
                done_bottles += 1
            except ApiError as e:
                problems.append(f"bottle {b['name']} ({b['id']}): {e}")

        done_tastings = 0
        for t in tastings:
            body = {
                "bottleId": t["bottle_id"], "groupId": None, "scoreHalfSteps": t["score_half_steps"],
                "nose": t.get("nose"), "palate": t.get("palate"), "finish": t.get("finish"),
                "flavorWords": t.get("flavor_words") or [], "pricePaidEur": t.get("price_paid_eur"),
                "tastedAt": iso_ms(t["tasted_at"]), "editedAt": iso_ms(t["created_at"]),
            }
            try:
                api.call("PUT", f"tastings/{t['id']}", body)
                done_tastings += 1
            except ApiError as e:
                problems.append(f"tasting {t['id']} ({t['tasted_at'][:10]}): {e}")
    finally:
        try:
            api.call("POST", "auth/logout")
        except (ApiError, OSError):
            pass

    print(f"\nImported: {done_bottles}/{len(own)} bottles ({uploads} photo files), {done_tastings}/{len(tastings)} tastings.")
    with_photo = [t for t in tastings if t.get("photo_path")]
    if with_photo:
        print(f"Not imported: the photos of {len(with_photo)} tastings (the API has no tasting photos; they stay in the export).")
    if others:
        print(f"Not imported: {len(others)} bottles of others and your {len(skipped_tastings)} tastings of them "
              "(see --adopt-others-bottles):")
        for b in others:
            print(f"    {b['name']}")
    if export.get("missingFiles"):
        print(f"Files the export couldn't download: {len(export['missingFiles'])}")
    if problems:
        print("\nProblems:")
        for p in problems:
            print(f"  - {p}")
        sys.exit(1)


if __name__ == "__main__":
    main()
