#!/usr/bin/env python3
"""Unauthenticated HTTPS checks, never sends credentials or logs response bodies."""
import argparse
import json
import ssl
import urllib.request
import urllib.error
from urllib.parse import urlsplit

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

def probe(base, path, expected):
    u = urlsplit(base)
    if u.scheme != "https" or not u.hostname or u.username or u.password or u.query or u.fragment or u.path not in ("", "/"):
        raise ValueError("Expected HTTPS origin")
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    request = urllib.request.Request(base.rstrip("/") + path, headers={"Accept": "application/json"})
    try:
        with opener.open(request, timeout=10) as response:
            status = response.status
    except urllib.error.HTTPError as error:
        status = error.code
        error.close()
    return {"host": u.hostname, "path": path, "status": status, "ok": status in expected}

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--argos", required=True)
    parser.add_argument("--promethee", required=True)
    args = parser.parse_args()
    checks = [(args.argos, "/api/v1/hermes/session", {401}),
              (args.argos, "/api/v1/me", {401}),
              (args.promethee, "/api/v1/me", {401}),
              (args.promethee, "/api/v1/operations", {401})]
    results = []
    for base, path, expected in checks:
        try:
            results.append(probe(base, path, expected))
        except (OSError, ValueError):
            results.append({"path": path, "ok": False, "error": "connection or configuration failure"})
    print(json.dumps(results, indent=2))
    return 0 if all(row["ok"] for row in results) else 1

if __name__ == "__main__":
    raise SystemExit(main())
