"""Check a complete ordered capture against the Cacti and Kadupul specifications."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
import hashlib
import json
import subprocess
import time
import sys

from check import HERE, ROOT, strict, unique

sys.path.insert(0, str(HERE.parent / "Behavior"))
from harness import source_provenance, validate_capture

REFERENCE = ROOT / "tests/Golden/cacti-1.2.31/php-8.2"
CANDIDATE = ROOT / "tests/Golden/kadupul/php-8.4"


def read(path):
    return json.loads(path.read_text(), object_pairs_hook=unique)


def replay(data, revision, schema, scope):
    validate_capture("candidate", data)
    if data["revision"] != revision or data["schema_sha256"] != schema or data["php"] != "8.4":
        raise ValueError("stale or incompatible ordered capture")
    if data["provenance"] != source_provenance():
        raise ValueError("controller or application inputs changed")
    image = data["base_image"]
    if (image["ref"] not in (ROOT / "tests/behavior/Dockerfile").read_text()
            or ":8.4-apache@" not in image["ref"]
            or image["db_ref"].split("@")[1] not in (ROOT / "tests/behavior/compose.yml").read_text()):
        raise ValueError("runtime image does not match the pinned fixture")
    observed = data["scenarios"]
    if not scope or set(scope) != set(observed):
        raise ValueError("ordered scenario inventory changed")
    rows = {}
    for name, digest in scope.items():
        reference = REFERENCE / (name + ".json")
        if hashlib.sha256(reference.read_bytes()).hexdigest() != digest:
            raise ValueError(f"unreviewed Cacti reference change for {name}")
        expected = strict(read(reference))
        modern = strict(read(CANDIDATE / (name + ".json")))
        result = strict(observed[name])
        rows[name] = ("regression" if modern != result else
                      "unresolved" if expected != modern else "passed")
    return rows


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--target", choices=["ci-smoke", "kadupul"], default="kadupul")
    parser.add_argument("--since", type=int, required=True)
    args = parser.parse_args()
    path = ROOT / "tests/behavior/results" / args.target / "observations.json"
    if not args.since <= path.stat().st_mtime <= time.time():
        raise ValueError("stale characterization report")
    data = read(path)
    if data["target"] != args.target:
        raise ValueError("unexpected characterization target")
    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    scope = read(HERE / "goldens.json")
    if len(scope) != 34:
        raise ValueError("reference scenario count changed")
    results = replay(data, revision, hashlib.sha256((ROOT / "cacti.sql").read_bytes()).hexdigest(), scope)
    print(json.dumps(results, indent=2))
    if any(status != "passed" for status in results.values()):
        raise SystemExit(1)


if __name__ == "__main__":
    main()
