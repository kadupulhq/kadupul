"""Validate scope and arithmetic of the published checkpoint, never a live CI pass."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from collections import Counter
import hashlib
import json
import re
from pathlib import Path

from check import HERE, ROOT, inventory, unique
from metrics import START

CHECKPOINT = ROOT / "docs/testing/migration-scorecard.json"
CRITICAL = {"IdentityAccess", "Platform", "Automation", "Collection", "DataInput",
            "GraphDefinition", "Graphing", "Telemetry", "Monitoring", "Alerting", "Inventory"}


def read(path: Path):
    return json.loads(path.read_text(), object_pairs_hook=unique)


def validate(data):
    if data["start"] != START or data["complete"] is not False:
        raise ValueError("expected an incomplete checkpoint against the recorded start")
    required = {"conversion", "discovery", "duplication", "PHPStan", "Deptrac", "lines", "branches",
                "flakes", "unexplainedSkips", "warnings", "coverageRegressions", "parity", "ordered",
                "paired", "functions.modern", "functions.paired", "mutation.overall"}
    required.update("mutation." + module for module in CRITICAL)
    if data["caseMapSha256"] != "43183292f60a7c97691164eadfc20c417263279acf46a683c017af8cb2089a57":
        raise ValueError("original-to-final mapping changed")
    metrics = data["metrics"]
    if set(data["critical"]) != CRITICAL or set(metrics) != required:
        raise ValueError("measurement or critical scope changed")
    for name, key in (("symfony", "baseline"), ("verified-symfony", "numerator")):
        event = data["eventDiagnostics"]["baseline" if name == "symfony" else "current"]
        reported = sum(event["events"][kind] for kind in ("PHP Warning", "Warning"))
        messages = data["warningMessages"][name]
        if any(type(n) is not int or n <= 0 for n in messages.values()) or sum(messages.values()) + reported != metrics["warnings"][key]:
            raise ValueError("framework warning counts do not reconcile")
    if metrics["warnings"]["numerator"] != metrics["warnings"]["current"]:
        raise ValueError("incorrect current warning count")
    partial = data["mutationPartial"]
    if (partial["valid"] is not False or partial["observed"] >= partial["planned"]
            or sum(partial[k] for k in ("killed", "escaped", "errors", "uncovered", "timeouts")) != partial["observed"]
            or any(len(partial["reportedIds"][label]) != partial[k] for k, label in
                   (("timeouts", "Timed Out"), ("escaped", "Escaped"), ("uncovered", "Not Covered")))):
        raise ValueError("inconsistent partial mutation evidence")
    for key, row in metrics.items():
        if not {"scope", "baseline", "numerator", "denominator", "current", "target", "status", "evidence"} <= row.keys():
            raise ValueError(f"incomplete row {key}")
        if not row["scope"] or not row["evidence"] or not row["target"]:
            raise ValueError(f"missing evidence for {key}")
        if row["status"] not in {"passed", "failed", "blocked", "not applicable"}:
            raise ValueError(f"unknown status for {key}")
        hit, total = row["numerator"], row["denominator"]
        if row["status"] == "not applicable":
            if key not in ("lines", "branches") or total != 0:
                raise ValueError(f"ineligible exemption {key}")
            continue
        if row["status"] == "blocked":
            continue
        if type(hit) is not int or hit < 0:
            raise ValueError(f"missing measurement for {key}")
        if key in {"PHPStan", "Deptrac", "warnings", "unexplainedSkips", "flakes", "coverageRegressions"}:
            if total is not None:
                raise ValueError(f"unexpected denominator for {key}")
            passes = hit == 0
        else:
            if type(total) is not int or total <= 0 or hit > total:
                raise ValueError(f"invalid denominator for {key}")
            if key == "duplication":
                passes = 100 * hit < 5 * total
            elif key.startswith("mutation."):
                passes = 100 * hit >= (80 if key == "mutation.overall" else 90) * total
            elif key in ("lines", "branches"):
                passes = 100 * hit >= (95 if key == "lines" else 90) * total
            else:
                passes = hit == total
        if passes != (row["status"] == "passed"):
            raise ValueError(f"status contradicts counts for {key}")
    pairs = inventory(read(HERE / "contracts.json"))
    ordered = data["orderedResults"]
    if set(pairs) != set(data["pairedLogs"]) or set(ordered) != set(read(HERE / "goldens.json")):
        raise ValueError("paired or ordered evidence omitted")
    if set(ordered.values()) - {"passed", "regression", "unresolved", "blocked"}:
        raise ValueError("unknown ordered outcome")
    paired_passed = 0
    for key, result in data["pairedLogs"].items():
        if (not isinstance(result, dict) or not isinstance(result.get("sha256"), str)
                or not re.fullmatch("[0-9a-f]{64}", result["sha256"])
                or result.get("status") not in {"passed", "unresolved", "blocked"}):
            raise ValueError(f"invalid paired evidence for {key}")
        paired_passed += int(result["status"] == "passed")
    if data["approvedDifferences"]:
        raise ValueError("no approved differences at start")
    functions = data["functionResults"]
    digest = hashlib.sha256("\n".join(sorted(functions)).encode()).hexdigest()
    if len(functions) != 1460 or digest != "e8c676b25a2aaff64e8540370233e452ec4b3e160011c58f5b234ea2f304cde2":
        raise ValueError("missing function cases")
    function_counts = Counter(functions.values())
    if dict(function_counts) != data["functionSummary"]:
        raise ValueError("function summary does not reconcile")
    if set(function_counts) - {"agreement", "blocked", "unresolved", "regression"}:
        raise ValueError("unknown function outcome")
    ordered_passed = sum(status == "passed" for status in ordered.values())
    agreements = function_counts["agreement"]
    for key, hit, total in [("conversion", 14977, 14977), ("discovery", 21113, 21113),
                            ("paired", paired_passed, 75), ("ordered", ordered_passed, 34),
                            ("functions.paired", agreements, 1460), ("functions.modern", 1460, 1460),
                            ("parity", paired_passed + ordered_passed + agreements, 1569)]:
        row = metrics[key]
        if (row["numerator"], row["denominator"]) != (hit, total):
            raise ValueError(f"evidence does not reconcile for {key}")


if __name__ == "__main__":
    validate(read(CHECKPOINT))
    print("Historical checkpoint reconciles. Open targets still require fresh evidence.")
