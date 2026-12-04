#!/usr/bin/env bash
# Prepare an immutable release candidate; never deploy or publish.
set -euo pipefail
umask 077
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"
[[ $# -eq 3 ]] || { echo "Usage: prepare_release.sh VERSION EVIDENCE_JSON OUTPUT_DIRECTORY" >&2; exit 2; }
version="$1"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Expected stable semantic version" >&2; exit 2; }
[[ -z "$(git status --porcelain --untracked-files=no)" ]] || { echo "Tracked working tree must be clean" >&2; exit 1; }
revision="$(git rev-parse HEAD)"
python3 ops/lot19/release_gate.py --revision "$revision" "$2"
for app in airinter-id promethee; do
  (cd "$app"; composer validate --no-check-publish; composer audit --locked --no-dev)
done
output="$3"
mkdir -p "$output"
python3 - "$version" "$revision" "$output" <<'PY'
import hashlib, json, sys
from pathlib import Path
version, revision, output = sys.argv[1:]
manifest = {"version": version, "revision": revision, "lock_sha256": {
    name: hashlib.sha256(Path(name, "composer.lock").read_bytes()).hexdigest()
    for name in ("airinter-id", "promethee")
}, "state": "candidate-not-deployed"}
with Path(output, "release-manifest.json").open("x") as stream:
    json.dump(manifest, stream, indent=2)
    stream.write("\n")
PY
echo "Release candidate prepared; publication requires separate approval."
