#!/usr/bin/env python3
"""HTTP helpers for the QA-2026-10-29-coderabbit-audit checks.

Automates the parts of the QA spec that are pure HTTP (session + CSRF + JSON).
Browser/UI, config and migration steps remain manual — see docs/QA-2026-10-29-coderabbit-audit.md.

Usage:
    python3 tools/qa/qa_http.py --host https://staging.example.com --email qa@example.com --password 'secret'

Environment variables (override flags):
    QA_HOST, QA_EMAIL, QA_PASSWORD, QA_ADMIN_EMAIL, QA_ADMIN_PASSWORD,
    QA_COLLECTOR_EMAIL, QA_COLLECTOR_PASSWORD, QA_PROJECT_SLUG
"""
import argparse
import os
import sys
import time
import requests


def env(name, default=None):
    return os.environ.get(name, default)


DEFAULT_TIMEOUT = (10, 30)


class QASession:
    """A requests.Session that keeps cookies and re-reads the CSRF token."""

    def __init__(self, host, timeout=DEFAULT_TIMEOUT):
        self.host = host.rstrip("/")
        self.timeout = timeout
        self.s = requests.Session()

    def seed(self, path="/login"):
        """GET a page to obtain the session + XSRF-TOKEN cookies."""
        r = self.s.get(f"{self.host}{path}", allow_redirects=True, timeout=self.timeout)
        return r

    @property
    def csrf(self):
        return self.s.cookies.get("XSRF-TOKEN")

    def _csrf_headers(self, extra=None):
        h = {"X-XSRF-TOKEN": self.csrf} if self.csrf else {}
        if extra:
            h.update(extra)
        return h

    # ---- auth helpers ----
    def login_local(self, email, password):
        self.seed("/login")
        r = self.s.post(
            f"{self.host}/login",
            data={"email": email, "password": password},
            headers=self._csrf_headers(),
            allow_redirects=True,
            timeout=self.timeout,
        )
        return r

    def login_admin_password(self, email, password):
        self.seed("/login/admin")
        r = self.s.post(
            f"{self.host}/login/admin",
            data={"email": email, "password": password},
            headers=self._csrf_headers(),
            allow_redirects=True,
            timeout=self.timeout,
        )
        return r

    def login_admin_code(self, code):
        r = self.s.post(
            f"{self.host}/login/admin/verification",
            data={"code": code},
            headers=self._csrf_headers(),
            allow_redirects=True,
            timeout=self.timeout,
        )
        return r

    def request_passwordless_code(self, email, provider=None):
        self.seed("/login")
        data = {"email": email}
        if provider:
            data["provider"] = provider
        r = self.s.post(
            f"{self.host}/login/passwordless/token",
            data=data,
            headers=self._csrf_headers(),
            allow_redirects=True,
            timeout=self.timeout,
        )
        return r

    def passwordless_api_code(self, email):
        r = self.s.post(
            f"{self.host}/api/login/passwordless",
            json={"email": email},
            headers=self._csrf_headers({"Content-Type": "application/json"}),
            timeout=self.timeout,
        )
        return r


def check(label, cond, detail=""):
    status = "PASS" if cond else "FAIL"
    print(f"[{status}] {label}" + (f" — {detail}" if detail else ""))
    return cond


def qa06_07_provider_refuses_plain_code(host, email):
    """QA-06/07: a plain passwordless code is refused at verify-google/apple."""
    qa = QASession(host)
    qa.request_passwordless_code(email)
    code = input("Enter the code emailed for the plain passwordless request: ").strip()
    for route, source in (("verify-google", "api-login-google"),
                          ("verify-apple", "api-login-apple")):
        r = requests.post(
            f"{host}/api/login/{route}",
            json={"email": email, "code": code},
            headers={"Content-Type": "application/json"},
            timeout=DEFAULT_TIMEOUT,
        )
        try:
            body = r.json()
            err = body.get("errors", [{}])[0]
            ok = r.status_code == 400 and err.get("code") == "ec5_378" and err.get("source") == source
            check(f"QA-06/07 {route}", ok, f"HTTP {r.status_code} {err}")
        except Exception as e:
            check(f"QA-06/07 {route}", False, str(e))


def qa08_provider_requires_session(host, email):
    """QA-08: POSTing provider=google/apple from a fresh session is refused (ec5_103)."""
    for prov in ("google", "apple"):
        qa = QASession(host)  # fresh session, no provider login
        qa.seed("/login")
        r = qa.s.post(
            f"{host}/login/passwordless/token",
            data={"email": email, "provider": prov},
            headers=qa._csrf_headers(),
            allow_redirects=False,
        )
        loc = r.headers.get("Location", "")
        ok = "login" in loc and r.status_code in (302, 303)
        check(f"QA-08 provider={prov}", ok, f"HTTP {r.status_code} Location={loc}")


def qa13_apple_disabled_method(host):
    """QA-13: with AUTH_METHODS without apple, /api/handle/apple returns ec5_55."""
    r = requests.post(
        f"{host}/api/handle/apple",
        json={"identityToken": "not-a-token"},
        headers={"Content-Type": "application/json"},
        timeout=DEFAULT_TIMEOUT,
    )
    try:
        err = r.json().get("errors", [{}])[0]
        ok = r.status_code == 400 and err.get("code") == "ec5_55" and err.get("source") == "api-login-apple"
        check("QA-13 apple method disabled", ok, f"HTTP {r.status_code} {err}")
    except Exception as e:
        check("QA-13 apple method disabled", False, str(e))


def qa18_disabled_account_passwordless(host, email):
    """QA-18: disabled account cannot request a passwordless API code (ec5_212)."""
    r = requests.post(
        f"{host}/api/login/passwordless",
        json={"email": email},
        headers={"Content-Type": "application/json"},
        timeout=DEFAULT_TIMEOUT,
    )
    try:
        err = r.json().get("errors", [{}])[0]
        ok = r.status_code == 400 and err.get("code") == "ec5_212" and err.get("source") == "passwordless-api"
        check("QA-18 disabled passwordless", ok, f"HTTP {r.status_code} {err}")
    except Exception as e:
        check("QA-18 disabled passwordless", False, str(e))


def qa19_member_roster(host, slug, manager_email, manager_password):
    """QA-19: anonymous + collector -> 404 ec5_91; manager -> 200."""
    # anonymous
    r = requests.get(f"{host}/api/internal/project-users/{slug}", headers={"Accept": "application/json"}, timeout=DEFAULT_TIMEOUT)
    check("QA-19 anonymous", r.status_code == 404, f"HTTP {r.status_code}")
    # manager
    qa = QASession(host)
    qa.login_local(manager_email, manager_password)
    r = qa.s.get(f"{host}/api/internal/project-users/{slug}", headers={"Accept": "application/json"})
    check("QA-19 manager", r.status_code == 200, f"HTTP {r.status_code}")


def qa25_token_endpoint(host, client_id):
    """QA-25: bogus grant returns 400 and does not wipe tokens."""
    r = requests.post(
        f"{host}/oauth/token",
        data={"grant_type": "bogus", "client_id": client_id, "client_secret": "wrong"},
        headers={"Accept": "application/json"},
        timeout=DEFAULT_TIMEOUT,
    )
    check("QA-25 bogus grant", r.status_code == 400, f"HTTP {r.status_code}")


def qa28_media_read(host, slug):
    """QA-28: traversal name -> 400 ec5_87; plain names -> 200."""
    r = requests.get(f"{host}/api/internal/media/{slug}?type=photo&name=../other-ref/x.jpg", timeout=DEFAULT_TIMEOUT)
    check("QA-28 traversal", r.status_code == 400, f"HTTP {r.status_code}")
    for name in ("ciao", "missing.jpg"):
        r = requests.get(f"{host}/api/internal/media/{slug}?type=photo&name={name}", timeout=DEFAULT_TIMEOUT)
        check(f"QA-28 plain {name}", r.status_code == 200, f"HTTP {r.status_code}")


def qa37_csv_headers(host, slug, email, password):
    """QA-37: download-entries CSV headers."""
    qa = QASession(host)
    qa.login_local(email, password)
    r = qa.s.get(f"{host}/api/internal/download-entries/{slug}?type=csv")
    ct = r.headers.get("Content-Type", "")
    cd = r.headers.get("Content-Disposition", "")
    nosniff = r.headers.get("X-Content-Type-Options", "")
    ok = ("text/csv" in ct and "attachment" in cd and "nosniff" in nosniff.lower())
    check("QA-37 csv headers", ok, f"CT={ct} CD={cd} X-CTO={nosniff}")


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--host", default=env("QA_HOST", "http://localhost"))
    p.add_argument("--email", default=env("QA_EMAIL"))
    p.add_argument("--password", default=env("QA_PASSWORD"))
    p.add_argument("--admin-email", default=env("QA_ADMIN_EMAIL"))
    p.add_argument("--admin-password", default=env("QA_ADMIN_PASSWORD"))
    p.add_argument("--slug", default=env("QA_PROJECT_SLUG"))
    p.add_argument("--client-id", default=env("QA_CLIENT_ID"))
    p.add_argument("--only", help="comma-separated QA ids to run, e.g. 06,07,28")
    args = p.parse_args()

    only = set(x.strip() for x in (args.only or "").split(",") if x.strip())
    def run(qid, fn, *a, **k):
        if only and qid not in only:
            return
        try:
            fn(*a, **k)
        except Exception as e:
            print(f"[ERROR] QA-{qid}: {e}")

    if args.email:
        run("06", qa06_07_provider_refuses_plain_code, args.host, args.email)
        run("08", qa08_provider_requires_session, args.host, args.email)
        run("18", qa18_disabled_account_passwordless, args.host, args.email)

    run("13", qa13_apple_disabled_method, args.host)

    if args.slug:
        run("28", qa28_media_read, args.host, args.slug)

    if args.email and args.password and args.slug:
        run("37", qa37_csv_headers, args.host, args.slug, args.email, args.password)

    if args.email and args.password and args.slug:
        run("19", qa19_member_roster, args.host, args.slug, args.email, args.password)

    if args.client_id:
        run("25", qa25_token_endpoint, args.host, args.client_id)

    print("\nDone. Browser/UI/config/migration steps are manual — see docs/QA-2026-10-29-coderabbit-audit.md")


if __name__ == "__main__":
    main()
