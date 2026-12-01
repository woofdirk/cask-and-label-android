#!/usr/bin/env python3
"""
One-off export of YOUR OWN Cask & Label data from Supabase (the 0.1 backend), before moving to our own API.

Signs in as you (e-mail + password, the password is asked without echo), exactly as the 0.1 app did, so Supabase's
row-level security decides what comes back: nothing of anyone else is read beyond what the app already showed you.
Reads only; changes nothing in Supabase.

It saves into ~/cask-and-label-export/<date-time>/ (outside the repo, never commit it):
  export.json   your profile, your tastings, the bottles they're of, the bottles you made or hold, your holder rows,
                the extra photos (back/box) of your own bottles
  files/        the photo files (label, back, box, and tasting photos), named by their storage path

Then: scripts/import-to-api.py <that folder> --target test

Usage: python3 scripts/export-supabase.py [--email you@example.com]
The Supabase project and its publishable key come from local.properties (supabase.projectRef, supabase.publishableKey),
as the 0.1 build did.
"""
import argparse
import datetime
import getpass
import json
import os
import pathlib
import sys
import urllib.error
import urllib.parse
import urllib.request

BUCKET = "bottle-photos"
DEFAULT_PROJECT = "dccuodnhizifzwnnvchb"


def local_properties() -> dict:
    path = pathlib.Path(__file__).resolve().parent.parent / "local.properties"
    props = {}
    if path.exists():
        for line in path.read_text().splitlines():
            if "=" in line and not line.lstrip().startswith("#"):
                k, v = line.split("=", 1)
                props[k.strip()] = v.strip()
    return props


class SupabaseError(Exception):
    pass


class Supabase:
    def __init__(self, url: str, key: str):
        self.url = url.rstrip("/")
        self.key = key
        self.token = None

    def _request(self, method, path, body=None, raw=False):
        headers = {"apikey": self.key, "Accept": "application/json"}
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        req = urllib.request.Request(self.url + path, data=data, headers=headers, method=method)
        try:
            with urllib.request.urlopen(req, timeout=60) as resp:
                content = resp.read()
        except urllib.error.HTTPError as e:
            detail = e.read().decode(errors="replace")[:300]
            raise SupabaseError(f"Supabase answered {e.code} on {path.split('?')[0].split('/')[1]}: {detail}")
        return content if raw else json.loads(content or b"null")

    def sign_in(self, email, password):
        answer = self._request("POST", "/auth/v1/token?grant_type=password", {"email": email, "password": password})
        self.token = answer["access_token"]
        return answer["user"]

    def select(self, table, **filters):
        query = {"select": "*"}
        query.update(filters)
        return self._request("GET", f"/rest/v1/{table}?" + urllib.parse.urlencode(query))

    def download(self, path):
        quoted = urllib.parse.quote(path)
        try:
            return self._request("GET", f"/storage/v1/object/authenticated/{BUCKET}/{quoted}", raw=True)
        except SupabaseError as direct:
            # The 0.1 app loaded photos through signed links: ask one, then fetch it.
            try:
                signed = self._request("POST", f"/storage/v1/object/sign/{BUCKET}/{quoted}", {"expiresIn": 120})
                link = signed.get("signedURL") or signed.get("signedUrl")
                with urllib.request.urlopen(self.url + "/storage/v1" + link, timeout=60) as resp:
                    return resp.read()
            except (SupabaseError, urllib.error.URLError, AttributeError, TypeError) as e:
                raise SupabaseError(f"{direct} | signed link: {e}")


def in_list(ids):
    return "in.(" + ",".join(ids) + ")"


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--email")
    args = parser.parse_args()

    if not sys.stdin.isatty():
        sys.exit("This asks for your password: run it in a normal terminal (not with ! in Claude Code).")
    props = local_properties()
    key = props.get("supabase.publishableKey") or os.environ.get("SUPABASE_PUBLISHABLE_KEY")
    if not key:
        sys.exit("No supabase.publishableKey in local.properties (or SUPABASE_PUBLISHABLE_KEY).")
    project = props.get("supabase.projectRef", DEFAULT_PROJECT)
    sb = Supabase(f"https://{project}.supabase.co", key)

    email = args.email or input("E-mail (Supabase account): ").strip()
    try:
        user = sb.sign_in(email, getpass.getpass("Password (not shown): "))
    except SupabaseError as e:
        sys.exit(f"Sign-in to Supabase failed: {e}")
    uid = user["id"]
    print(f"Signed in to Supabase as {email}.")

    profile = (sb.select("profiles", id=f"eq.{uid}") or [None])[0]
    tastings = sb.select("tastings", user_id=f"eq.{uid}", order="tasted_at.asc")
    holders = sb.select("bottle_holders", user_id=f"eq.{uid}")
    own = sb.select("bottles", created_by=f"eq.{uid}")

    wanted = {t["bottle_id"] for t in tastings} | {h["bottle_id"] for h in holders}
    known = {b["id"] for b in own}
    others = sb.select("bottles", id=in_list(sorted(wanted - known))) if wanted - known else []
    bottles = own + others
    # Holder rows of my own bottles (also those I added for others), so the import knows "Fles van".
    own_holders = sb.select("bottle_holders", bottle_id=in_list(sorted(known))) if known else []
    photos = sb.select("bottle_photos", bottle_id=in_list(sorted(known))) if known else []

    stamp = datetime.datetime.now().strftime("%Y%m%d-%H%M%S")
    out = pathlib.Path.home() / "cask-and-label-export" / stamp
    files_dir = out / "files"
    files_dir.mkdir(parents=True)
    os.chmod(out.parent, 0o700)

    paths = [b["label_photo_path"] for b in bottles if b.get("label_photo_path")]
    paths += [p["storage_path"] for p in photos]
    paths += [t["photo_path"] for t in tastings if t.get("photo_path")]
    files, missing = {}, []
    for path in sorted(set(paths)):
        try:
            content = sb.download(path)
        except SupabaseError as e:
            missing.append(f"{path}: {e}")
            continue
        local = files_dir / path.replace("/", "__")
        local.write_bytes(content)
        files[path] = str(local.relative_to(out))

    export = {
        "source": f"supabase:{project}",
        "exportedAt": datetime.datetime.now(datetime.timezone.utc).isoformat(),
        "user": {"id": uid, "email": email},
        "profile": profile,
        "bottles": bottles,
        "holders": sorted({json.dumps(h, sort_keys=True) for h in holders + own_holders}),
        "bottlePhotos": photos,
        "tastings": tastings,
        "files": files,
        "missingFiles": missing,
    }
    export["holders"] = [json.loads(h) for h in export["holders"]]
    (out / "export.json").write_text(json.dumps(export, indent=2, ensure_ascii=False))

    print(f"\nSaved in {out}")
    print(f"  profile:      {'yes' if profile else 'none'}")
    print(f"  tastings:     {len(tastings)}")
    print(f"  bottles:      {len(own)} of your own, {len(others)} of others (tasted or on your list)")
    print(f"  extra photos: {len(photos)} (back/box)")
    print(f"  files:        {len(files)} downloaded" + (f", {len(missing)} missing:" if missing else ""))
    for m in missing:
        print(f"    {m}")
    print(f"\nNext: python3 scripts/import-to-api.py {out} --target test")


if __name__ == "__main__":
    try:
        main()
    except SupabaseError as e:
        sys.exit(str(e))
