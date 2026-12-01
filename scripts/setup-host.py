#!/usr/bin/env python3
"""
Set up the Cask & Label API on the Combell shared host (plan step 3), through Combell's API v2.

The sites themselves (DNS record, folder, subsite, HTTPS) are made by hand in the control panel (decided 30 Nov
2026, Dirk); this script only checks them. All *-api.webweaver.be apps live under /subsites/api.webweaver.be/,
which is only a folder (one FTP user for all of them): api.webweaver.be is NOT a site and must never become one,
or its document root would serve every app's .env.

DRY RUN IS THE DEFAULT: it reads what exists and shows what it would do. Pass --apply to make the changes.
Every step checks first, so running it again only does what's still missing.

For one target (--target prod | test):
  1. the hosting account: PHP version (only checked: it's shared with the other sites, never changed here),
     SSH host and user, IP address;
  2-4. CHECKS ONLY: the site  cask-and-label-api[-test].webweaver.be, its DNS record, Let's Encrypt and the
     automatic HTTPS redirect (made by hand in the control panel);
  5. the MySQL database (and its user, made with it);
  6. server/_prd/<target>/.env with fresh secrets (pepper, migrate token, file signing key) and the database login.
     An existing .env is never overwritten: the pepper must never change once there are accounts;
  7. the scheduled tasks: bin/cron-5min.sh every 5 minutes, bin/cron-nightly.sh at 03:00.

Secrets are never printed. Combell API credentials come from the environment (COMBELL_API_KEY, COMBELL_API_SECRET)
or the desktop keyring:  secret-tool store --label="Combell API" service combell-api user key   (and  user secret).
Combell only accepts API calls from IP addresses whitelisted in its control panel.

Without the Combell API:
  scripts/setup-host.py --target test --make-env
writes server/_prd/test/.env with fresh secrets and the login of the database made by hand. It asks for the database
host and password (not echoed); nothing is sent anywhere.

Usage:
  scripts/setup-host.py --target test            # dry run
  scripts/setup-host.py --target test --apply
"""

import argparse
import base64
import hashlib
import hmac
import json
import os
import secrets
import string
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

BASE_URL = "https://api.combell.com"
API_PREFIX = "/v2"
REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

ZONE = "webweaver.be"
TARGETS = {
    # Databases made by hand (30 Nov 2026); the user name is the database name.
    "prod": {"host": "cask-and-label-api.webweaver.be", "root": "/subsites/api.webweaver.be/cask-and-label-api", "database": "ID141775_apicasklabel"},
    "test": {"host": "cask-and-label-api-test.webweaver.be", "root": "/subsites/api.webweaver.be/cask-and-label-api-test", "database": "ID141775_apicasklabeltst"},
}
TASKS = [("*/5 * * * *", "bin/cron-5min.sh"), ("0 3 * * *", "bin/cron-nightly.sh")]
MIN_PHP = (8, 2)


class CombellError(Exception):
    pass


class Combell:
    """HMAC-signed calls, as Combell documents them (same as Dropbox/Woofpilot/combell-dns)."""

    def __init__(self, key: str, secret: str):
        self.key, self.secret = key, secret.encode()

    def request(self, method, path, params=None, payload=None):
        path_and_query = API_PREFIX + path + ("?" + urllib.parse.urlencode(params) if params else "")
        body = json.dumps(payload).encode() if payload is not None else b""
        ts, nonce = str(int(time.time())), uuid.uuid4().hex
        content = base64.b64encode(hashlib.md5(body).digest()).decode() if body else ""
        message = f"{self.key}{method.lower()}{urllib.parse.quote(path_and_query.lower(), safe='')}{ts}{nonce}{content}"
        sig = base64.b64encode(hmac.new(self.secret, message.encode(), hashlib.sha256).digest()).decode()
        req = urllib.request.Request(BASE_URL + path_and_query, data=body or None, method=method)
        req.add_header("Authorization", f"hmac {self.key}:{sig}:{nonce}:{ts}")
        req.add_header("Accept", "application/json")
        if body:
            req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=60) as resp:
                raw = resp.read()
                return (json.loads(raw) if raw else None), resp.headers
        except urllib.error.HTTPError as e:
            raise CombellError(f"{method} {path} -> HTTP {e.code}: {e.read().decode(errors='replace')[:300]}") from None
        except urllib.error.URLError as e:
            raise CombellError(f"{method} {path} -> {e.reason}") from None

    def get(self, path, params=None):
        return self.request("GET", path, params)[0]

    def wait_for_job(self, headers):
        """POSTs that answer 202 point at a provisioning job; wait until it's done (at most ~3 minutes)."""
        location = headers.get("Location") if headers else None
        if not location or "/provisioningjobs/" not in location:
            return
        job = location.split("/provisioningjobs/")[-1]
        for _ in range(36):
            status = (self.get(f"/provisioningjobs/{job}") or {}).get("status")
            if status in ("finished", "Finished"):
                return
            if status in ("cancelled", "error", "Cancelled", "Error"):
                raise CombellError(f"provisioning job {job}: {status}")
            time.sleep(5)
        raise CombellError(f"provisioning job {job} not finished after 3 minutes; run again later")


def credentials():
    key, secret = os.environ.get("COMBELL_API_KEY"), os.environ.get("COMBELL_API_SECRET")
    if not (key and secret):
        try:
            key = subprocess.run(["secret-tool", "lookup", "service", "combell-api", "user", "key"], capture_output=True, text=True).stdout.strip()
            secret = subprocess.run(["secret-tool", "lookup", "service", "combell-api", "user", "secret"], capture_output=True, text=True).stdout.strip()
        except FileNotFoundError:
            pass
    if not (key and secret):
        sys.exit("ERROR: no Combell API credentials (COMBELL_API_KEY/COMBELL_API_SECRET, or the keyring; see --help).")
    return key, secret


def db_password() -> str:
    """Combell's rules: 8-20 characters, letters and digits, at least one of each. 20 random ones (~119 bits)."""
    alphabet = string.ascii_letters + string.digits
    while True:
        pw = "".join(secrets.choice(alphabet) for _ in range(20))
        if any(c.isdigit() for c in pw) and any(c.isalpha() for c in pw):
            return pw


class Setup:
    def __init__(self, api: Combell, target: str, hosting: str, apply: bool):
        self.api, self.t, self.hosting, self.apply = api, TARGETS[target], hosting, apply
        self.target = target
        self.env_path = os.path.join(REPO, "server", "_prd", target, ".env")
        self.changes = 0

    def step(self, done: bool, what: str, action=None):
        if done:
            print(f"  ok    {what}")
            return None
        self.changes += 1
        if not self.apply:
            print(f"  TODO  {what}")
            return None
        print(f"  DO    {what}")
        return action() if action else None

    def run(self):
        host, root = self.t["host"], self.t["root"]
        print(f"== {self.target}: {host} on the hosting {self.hosting} ({'APPLY' if self.apply else 'dry run'})")

        accounts = self.api.get("/accounts", {"asset_type": "linux_hosting", "identifier": self.hosting}) or []
        if not accounts:
            sys.exit(f"ERROR: no Linux hosting account {self.hosting} for these API credentials.")
        account_id = accounts[0]["id"]
        detail = self.api.get(f"/linuxhostings/{self.hosting}")
        php = tuple(int(x) for x in (detail.get("php_version") or "0.0").split(".")[:2])
        print(f"  info  PHP {detail.get('php_version')} (needs {MIN_PHP[0]}.{MIN_PHP[1]}+), SSH {detail.get('ssh_username')}@{detail.get('ssh_host')}, IP {detail.get('ip')}")
        if php < MIN_PHP:
            print(f"  WARN  PHP is older than {MIN_PHP[0]}.{MIN_PHP[1]}: set the version in the control panel (it applies to every site of this hosting).")

        # 2-4. The site, made by hand: only checked.
        sites = detail.get("sites") or []
        site = next((x for x in sites if x.get("name") == host or any(h.get("name") == host for h in (x.get("host_headers") or []))), None)
        label = host[: -len(ZONE) - 1]
        records = self.api.get(f"/dns/{ZONE}/records", {"take": 1000}) or []
        checks = [
            (site is not None, f"site {host} (path {site.get('path') if site else '?'}; expected …{root}/public)"),
            (any(r.get("record_name") in (label, host) and r.get("type") in ("A", "AAAA", "CNAME") for r in records), f"DNS record {label}.{ZONE}"),
            (bool(site and site.get("ssl_enabled")), f"HTTPS (Let's Encrypt) for {host}"),
            (bool(site and site.get("https_redirect_enabled")), f"HTTP -> HTTPS redirect for {host}"),
        ]
        for ok, what in checks:
            print(f"  {'ok  ' if ok else 'MISSING'}  {what}{'' if ok else '  -> in the control panel'}")
        if any(x.get("name") == "api.webweaver.be" for x in sites):
            print("  WARN  api.webweaver.be is a site: its document root would serve every app's .env. Remove that site.")

        # 5 + 6. Database and .env.
        databases = [d for d in (self.api.get("/mysqldatabases", {"take": 1000}) or []) if d.get("name", "") == self.t["database"]]
        password = None
        if not databases:
            password = db_password()

            def create():
                _, headers = self.api.request("POST", "/mysqldatabases", payload={"database_name": self.t["database"], "account_id": account_id, "password": password})
                self.api.wait_for_job(headers)
            self.step(False, f"MySQL database *{self.t['database']} (and its user)", create)
            if self.apply:
                databases = [d for d in (self.api.get("/mysqldatabases", {"take": 1000}) or []) if d.get("name", "").endswith(self.t["database"].split("_", 1)[-1])]
        else:
            self.step(True, f"MySQL database {databases[0]['name']} on {databases[0].get('hostname')}")
        db = databases[0] if databases else None
        user = None
        if db:
            users = self.api.get(f"/mysqldatabases/{db['name']}/users") or []
            user = users[0]["name"] if users else db["name"]

        self.step(os.path.exists(self.env_path), f".env in server/_prd/{self.target}/ (fresh secrets, database login)",
                  lambda: self.write_env(db, user, password))
        if os.path.exists(self.env_path) and password and db:
            print("  WARN  a new database was made but server/_prd/.env already existed: its database login was NOT changed. "
                  "Set the password with the control panel or the API, and put it in the .env yourself.")

        # 7. Scheduled tasks.
        tasks = self.api.get(f"/linuxhostings/{self.hosting}/scheduledtasks") or []
        for cron, script in TASKS:
            path = f"{root}/{script}"
            have = any(t.get("script_location") == path for t in tasks)
            self.step(have, f"scheduled task {cron}  {path}",
                      lambda cron=cron, path=path: self.api.request("POST", f"/linuxhostings/{self.hosting}/scheduledtasks",
                                                                     payload={"enabled": True, "cron_expression": cron, "script_location": path}))

        print(f"== {self.changes} change(s) {'made' if self.apply else 'to make (run again with --apply)'}.")

    def write_env(self, db, user, password):
        if db is None or password is None:
            sys.exit("ERROR: no database login to write (the database exists but has no known password): see --help.")
        template = open(os.path.join(REPO, "server", "env")).read()
        values = {
            "CI_ENVIRONMENT": "production",
            "app.baseURL": f"'https://{self.t['host']}/'",
            "database.default.hostname": db.get("hostname") or "localhost",
            "database.default.database": db["name"],
            "database.default.username": user,
            "database.default.password": password,
            "AUTH_PASSWORD_PEPPER": secrets.token_hex(32),
            "SYSTEM_MIGRATE_TOKEN": secrets.token_hex(32),
            "FILES_SIGNING_KEY": secrets.token_hex(32),
            "email.SMTPHost": "",
            "email.SMTPPort": "587",
            # The template's dev value is empty (Mailpit has no TLS); on the host: STARTTLS.
            "email.SMTPCrypto": "tls",
        }
        lines = []
        for line in template.splitlines():
            key = line.split("=", 1)[0].strip()
            if "=" in line and not line.lstrip().startswith("#") and key in values:
                line = f"{key} = {values.pop(key)}"
            lines.append(line)
        lines += [f"{k} = {v}" for k, v in values.items()]
        os.makedirs(os.path.dirname(self.env_path), mode=0o700, exist_ok=True)
        fd = os.open(self.env_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, "w") as fh:
            fh.write("\n".join(lines) + "\n")
        print(f"        written: server/_prd/{self.target}/.env (mode 600). Fill in the SMTP login and the Apple/Google/Claude keys.")


def make_env(target: str):
    import getpass
    setup = Setup(api=None, target=target, hosting="", apply=True)
    if os.path.exists(setup.env_path):
        sys.exit(f"ERROR: server/_prd/{target}/.env exists already; not overwriting it (the pepper must never change).")
    name = TARGETS[target]["database"]
    print(f"Database {name} (user {name}).")
    host = input("Database host (as in the control panel, e.g. ID141775_….db.webhosting.be): ").strip()
    password = getpass.getpass("Database password (not shown): ")
    if not host or not password or getpass.getpass("Again: ") != password:
        sys.exit("ERROR: no host, no password, or the two passwords differ. Nothing written.")
    setup.write_env({"name": name, "hostname": host}, name, password)


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--target", choices=sorted(TARGETS), required=True)
    ap.add_argument("--hosting", default=os.environ.get("COMBELL_HOSTING", "webweaver.be"),
                    help="the Combell Linux hosting that holds the site (default: webweaver.be, or COMBELL_HOSTING)")
    ap.add_argument("--apply", action="store_true", help="make the changes (default: dry run)")
    ap.add_argument("--make-env", action="store_true", help="only write the .env for a database made by hand (no API)")
    args = ap.parse_args()
    if args.make_env:
        make_env(args.target)
        return
    try:
        Setup(Combell(*credentials()), args.target, args.hosting, args.apply).run()
    except CombellError as e:
        sys.exit(f"ERROR: {e}")


if __name__ == "__main__":
    main()
