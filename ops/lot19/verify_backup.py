#!/usr/bin/env python3
"""Verify backup integrity against a separately trusted manifest; never restore data."""
import argparse
import hashlib
import hmac
import json
from pathlib import Path
import re

def verify(root, manifest):
    root = Path(root).resolve()
    entries = json.loads(Path(manifest).read_text(encoding="utf-8"))
    if not isinstance(entries, dict) or not entries:
        raise ValueError("Empty or invalid manifest")
    results = []
    for name, expected in entries.items():
        relative = Path(name)
        if relative.is_absolute() or ".." in relative.parts or not re.fullmatch(r"[a-fA-F0-9]{64}", str(expected)):
            raise ValueError("Invalid manifest entry")
        path = (root / relative).resolve()
        if not path.is_relative_to(root) or not path.is_file():
            results.append({"file": name, "ok": False})
            continue
        digest = hashlib.sha256()
        with path.open("rb") as stream:
            for chunk in iter(lambda: stream.read(1024 * 1024), b""):
                digest.update(chunk)
        results.append({"file": name, "ok": hmac.compare_digest(digest.hexdigest(), expected.lower())})
    return results

if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("directory")
    parser.add_argument("manifest")
    args = parser.parse_args()
    try:
        results = verify(args.directory, args.manifest)
    except (OSError, ValueError, TypeError):
        raise SystemExit("Backup verification failed: invalid manifest or inaccessible data")
    print(json.dumps(results, indent=2))
    raise SystemExit(0 if all(row["ok"] for row in results) else 1)
