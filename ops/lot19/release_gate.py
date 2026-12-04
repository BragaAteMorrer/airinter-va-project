#!/usr/bin/env python3
"""Fail closed unless release evidence covers the exact candidate revision."""
import argparse
import json
import re
from pathlib import Path

REQUIRED = ("ci", "dependency_audit", "host_preflight", "migration_rehearsal",
            "backup_restore", "anonymous_smoke", "authenticated_journey",
            "performance", "simulator_recovery", "rollback_rehearsal")

def validate(document, revision):
    if not re.fullmatch(r"[a-f0-9]{40}", revision):
        raise ValueError("Expected complete Git commit SHA")
    if not isinstance(document, dict) or document.get("revision") != revision:
        raise ValueError("Evidence revision differs from release candidate")
    checks = document.get("checks", {})
    if not isinstance(checks, dict):
        raise ValueError("Invalid checks")
    failures = []
    for key in REQUIRED:
        item = checks.get(key)
        if not isinstance(item, dict) or item.get("status") != "pass" or not isinstance(item.get("evidence"), str) or not item["evidence"].strip():
            failures.append(key)
    return failures

if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--revision", required=True)
    parser.add_argument("manifest")
    args = parser.parse_args()
    try:
        failures = validate(json.loads(Path(args.manifest).read_text()), args.revision)
    except (OSError, ValueError, TypeError):
        raise SystemExit("Invalid release evidence")
    print(json.dumps({"revision": args.revision, "missing_or_failed": failures, "eligible": not failures}, indent=2))
    raise SystemExit(bool(failures))
