"""Initialise the local MaxIOFS lab (idempotent).

- Replaces the default admin/admin password.
- Creates the module service account `svc-hostbill` (global admin, no tenant, no 2FA).

Secrets are written to lab/lab.secret (mode 600) and never printed.
The console API is read from LAB_CONSOLE (default http://127.0.0.1:9081).
Usage: python3 -I lab/bootstrap.py
"""
import json
import os
import secrets
import sys
import urllib.error
import urllib.request

API = os.environ.get("LAB_CONSOLE", "http://127.0.0.1:9081").rstrip("/") + "/api/v1"
HERE = os.path.dirname(os.path.abspath(__file__))
SECRET_FILE = os.path.join(HERE, "lab.secret")
SVC = "svc-hostbill"


def call(method, path, body=None, token=None):
    req = urllib.request.Request(API + path, method=method)
    req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", "Bearer " + token)
    data = json.dumps(body).encode() if body is not None else None
    try:
        with urllib.request.urlopen(req, data, timeout=20) as r:
            raw = r.read()
            return r.status, (json.loads(raw) if raw else {})
    except urllib.error.HTTPError as e:
        raw = e.read()
        try:
            return e.code, json.loads(raw)
        except ValueError:
            return e.code, {"raw": raw.decode(errors="replace")[:200]}


def data(r):
    return r.get("data", r) if isinstance(r, dict) else r


def login(user, pwd):
    st, r = call("POST", "/auth/login", {"username": user, "password": pwd})
    return r.get("access_token") if st == 200 else None


def save(s):
    fd = os.open(SECRET_FILE, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(s, f, indent=2)


def main():
    s = json.load(open(SECRET_FILE)) if os.path.exists(SECRET_FILE) else {}

    # 1. Admin: default password replaced
    tok = login("admin", s["admin_password"]) if "admin_password" in s else None
    if not tok:
        tok = login("admin", "admin")
        if not tok:
            sys.exit("failed: admin login impossible (no stored secret and no default password)")
        st, me = call("GET", "/auth/me", token=tok)
        new = "Lab-" + secrets.token_urlsafe(18)
        st, r = call("PUT", "/users/" + data(me)["id"] + "/password",
                     {"currentPassword": "admin", "newPassword": new}, tok)
        if st != 200:
            sys.exit(f"failed to change the admin password: HTTP {st} {r.get('error')}")
        s["admin_password"] = new
        save(s)
        tok = login("admin", new)
        print("admin: default password replaced")
    else:
        print("admin: already initialised")

    # 2. Service account
    st, users = call("GET", "/users", token=tok)
    if st != 200:
        sys.exit(f"failed to list users: HTTP {st}")
    if any(u.get("username") == SVC for u in data(users)):
        print(f"{SVC}: already exists")
    else:
        pwd = "Svc-" + secrets.token_urlsafe(18)
        st, r = call("POST", "/users", {"username": SVC, "password": pwd, "email": "svc-hostbill@lab.invalid",
                                        "roles": ["admin"]}, tok)
        if st not in (200, 201):
            sys.exit(f"failed to create {SVC}: HTTP {st} {r.get('error')}")
        s["svc_password"] = pwd
        save(s)
        print(f"{SVC}: created (admin role, no tenant)")

    # 3. Check: service account login and /auth/me
    st, me = call("GET", "/auth/me", token=login(SVC, s["svc_password"]))
    me = data(me)
    print("check /auth/me:", {k: me.get(k) for k in ("username", "roles", "tenantId", "twoFactorEnabled") if k in me})


if __name__ == "__main__":
    main()
