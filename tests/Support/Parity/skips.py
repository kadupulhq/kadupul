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
COUNTS = {"legacy": 15, "unit-coverage": 71, "symfony": 1613}


MINIMUM = {"symfony": 12932, "unit-coverage": 7381, "legacy": 3422}


def skipped_id(case):
    # Pest 5 Str::evaluable escapes underscores before replacing punctuation.
    method, sep, label = case.attrib["name"].partition(' with data set "')
    name = re.sub(r"[^a-zA-Z0-9_\x80-\U0010ffff]", "_", method.replace("_", "__"))
    return "P\\" + case.attrib["class"] + "::__pest_evaluable_" + name + ("#" + label[:-1] if sep else "")


def observations(events, junit, minimum, passed_ids=None):
    # Some unrelated warnings contain arbitrary bytes from negative fixtures.
    # Decode only the skip events. Reject duplicate or missing identities.
    records = {}
    passed = 0
    finished = False
    with events.open("rb") as stream:
        for line in stream:
            if line.startswith(b"Test Passed ("):
                passed += 1
                if passed_ids is not None:
                    match = re.fullmatch(r"Test Passed \((P\\.+::.+)\)", line.decode().rstrip())
                    if not match or match[1] in passed_ids:
                        raise ValueError("invalid or duplicate PCOV pass")
                    passed_ids.add(match[1])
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
    if passed_ids is not None and Counter(passed_ids) != Counter(
            skipped_id(case) for case in cases if case.find("skipped") is None):
        raise ValueError("JUnit and PCOV passes disagree")
    return records


def prerequisites():
    raw = LEDGER.read_bytes()
    if hashlib.sha256(raw).hexdigest() != "ec054d8db5bd7240826f1c53354ed97fec4385332c36405d740f236372441d24":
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


# Only these fixtures explicitly require PCOV in the parent process.
PCOV_PREREQUISITES = {
    r"P\Symfony\WorkerIoCoverageTest": "The actual copied-worker collector requires PCOV.",
    r"P\Symfony\FunctionsInventoryCoverageTest": "The native inventory command requires the coverage job PCOV extension.",
    r"P\Symfony\NativeCoverageStackTest": "The collector round-trip requires the coverage job's PCOV extension.",
    r"P\Symfony\SerializedCoverageTest": "A loaded report needs the coverage job's PCOV extension.",
    r"P\Symfony\CdefNativeProbeCoverageTest": "Actual PCOV is required for the producer refusal test.",
}


def checked_run(suite, events, junit, since, pcov_events=None, pcov_junit=None):
    paths = [events, junit]
    if pcov_events or pcov_junit:
        if suite != "symfony" or not (pcov_events and pcov_junit):
            raise ValueError("expected both Symfony PCOV reports")
        paths.extend([pcov_events, pcov_junit])
    if not all(since <= path.stat().st_mtime <= time.time() and path.stat().st_size for path in paths):
        raise ValueError("missing or stale skip evidence")

    actual = observations(events, junit, MINIMUM[suite])
    if pcov_events:
        passed = set()
        supplemental = observations(pcov_events, pcov_junit, 1, passed)
        if passed.intersection(supplemental):
            raise ValueError("conflicting PCOV outcomes")
        verify(suite, supplemental)
        # A driver-specific skip is covered only by a pass of the same Pest
        # case and data set. All other prerequisites still require ledger entries.
        actual = {key: reason for key, reason in actual.items()
                  if key not in passed or PCOV_PREREQUISITES.get(key.partition("::")[0]) != reason}
    verify(suite, actual)
    return len(actual)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--suite", choices=COUNTS, required=True)
    parser.add_argument("--events", type=Path, required=True)
    parser.add_argument("--junit", type=Path, required=True)
    parser.add_argument("--since", type=int, required=True)
    parser.add_argument("--pcov-events", type=Path)
    parser.add_argument("--pcov-junit", type=Path)
    args = parser.parse_args()
    count = checked_run(**vars(args))
    print(f"{count} {args.suite} skip prerequisites verified")
