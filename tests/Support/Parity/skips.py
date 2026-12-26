"""Check runtime skip IDs and reasons against reviewed prerequisites."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import time
import defusedxml.ElementTree as ET

from check import ROOT, unique

LEDGER = ROOT / "docs/testing/pest-skips.json"
COUNTS = {"legacy": 15, "unit-coverage": 71, "symfony": 1454}


MINIMUM = {"symfony": 12932, "unit-coverage": 7381, "legacy": 3422}


def skipped_id(case):
    # Pest 5 Str::evaluable escapes underscores before replacing punctuation.
    method, sep, label = case.attrib["name"].partition(' with data set "')
    name = re.sub(r"[^a-zA-Z0-9_\x80-\U0010ffff]", "_", method.replace("_", "__"))
    return "P\\" + case.attrib["class"] + "::__pest_evaluable_" + name + ("#" + label[:-1] if sep else "")


def observations(events, junit, minimum):
    # Some unrelated warnings contain arbitrary bytes from negative fixtures.
    # Decode only the skip events. Reject duplicate or missing identities.
    records = {}
    passed = 0
    finished = False
    with events.open("rb") as stream:
        for line in stream:
            if line.startswith(b"Test Passed ("):
                passed += 1
            if line.strip() == b"PHPUnit Finished (Shell Exit Code: 0)":
                finished = True
            if not line.startswith(b"Test Skipped "):
                continue
            match = re.fullmatch(r"Test Skipped \((P\\.+::.+)\)", line.decode().rstrip())
            reason = next(stream, b"").decode().strip()
            if not match or not reason or reason.startswith(("After Test Method", "Test Finished")):
                raise ValueError("missing skip identity or prerequisite")
            key = match[1]
            if key in records:
                raise ValueError(f"duplicate skip {key}")
            records[key] = reason

    report = ET.parse(junit).getroot().find("testsuite")
    cases = list(report.iter("testcase"))
    if (not finished or len(cases) < minimum or len(cases) != passed + len(records)
            or int(report.attrib["tests"]) != len(cases)
            or int(report.attrib["skipped"]) != len(records)
            or any(case.find(tag) is not None for case in cases for tag in ("failure", "error"))):
        raise ValueError("incomplete or failing runner evidence")
    expected = Counter(skipped_id(case) for case in cases if case.find("skipped") is not None)
    if expected != Counter(records.keys()):
        raise ValueError("JUnit and skip events disagree")
    return records


def prerequisites():
    raw = LEDGER.read_bytes()
    if hashlib.sha256(raw).hexdigest() != "c65233bc0a49984787d2e5b330b3c88c2403974594bb192aa5f5c2b7ae3b2153":
        raise ValueError("review prerequisite changes before updating the inventory")
    ledger = json.loads(raw, object_pairs_hook=unique)
    output = {}
    for suite, count in COUNTS.items():
        entries = {}
        for reason, ids in ledger[suite].items():
            if not reason.strip() or not ids:
                raise ValueError("empty prerequisite")
            for key in ids:
                if key in entries:
                    raise ValueError("duplicate prerequisite")
                entries[key] = reason
        if len(entries) != count:
            raise ValueError("unexpected skip inventory")
        output[suite] = entries
    return output


def verify(suite, actual):
    known = prerequisites()[suite]
    for key, reason in actual.items():
        if known.get(key) != reason:
            raise ValueError(f"new or changed skip in {suite}: {key}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--suite", choices=COUNTS, required=True)
    parser.add_argument("--events", type=Path, required=True)
    parser.add_argument("--junit", type=Path, required=True)
    parser.add_argument("--since", type=int, required=True)
    args = parser.parse_args()
    if not all(args.since <= path.stat().st_mtime <= time.time() and path.stat().st_size
               for path in (args.events, args.junit)):
        raise ValueError("missing or stale skip evidence")
    actual = observations(args.events, args.junit, MINIMUM[args.suite])
    verify(args.suite, actual)
    print(f"{len(actual)} {args.suite} skip prerequisites verified")
