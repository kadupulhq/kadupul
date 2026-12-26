"""Run Infection across every source module with uncovered mutants enabled."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from argparse import Namespace
from collections import Counter
import json
from pathlib import Path
import sys

import mutation_changed_lines as wrapper

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tests/Support/Parity"))
from metrics import mutation

from scorecard import CRITICAL


def summarize(report):
    stats = report["stats"]
    seen = set()
    modules = {}
    for key, count in (("killed", "killedCount"), ("escaped", "escapedCount"), ("uncovered", "notCoveredCount")):
        if len(report[key]) != stats[count]:
            raise ValueError(f"inconsistent {key} count")
        for mutant in report[key]:
            identity = mutant["id"]
            if not identity or identity in seen:
                raise ValueError("empty or repeated mutant ID")
            seen.add(identity)
            path = Path(mutant["mutator"]["originalFilePath"]).resolve()
            if not path.is_file():
                raise ValueError("mutant source unavailable")
            module = path.relative_to(ROOT / "src").parts[0]
            modules.setdefault(module, Counter())[count] += 1
    required = CRITICAL | {p.name for p in (ROOT / "src").iterdir() if p.is_dir() and any(p.rglob("*.php"))}
    if required - modules.keys():
        raise ValueError(f"missing source modules {sorted(required - modules.keys())}")
    rows = {}
    for name in sorted(modules.keys() | {"overall"}):
        threshold = 80 if name == "overall" else 90 if name in CRITICAL else None
        counts = stats.copy()
        if name != "overall":
            for field in ("killedCount", "notCoveredCount", "escapedCount"):
                counts[field] = modules[name][field]
            counts["totalMutantsCount"] = sum(modules[name].values())
        row = {"killed": counts["killedCount"], "uncovered": counts["notCoveredCount"],
               "escaped": counts["escapedCount"], "total": counts["totalMutantsCount"],
               "threshold": threshold, "status": "informational"}
        if threshold:
            try:
                mutation(counts, threshold)
                row["status"] = "passed"
            except ValueError as error:
                row.update(status="failed", reason=str(error))
        rows[name] = row
    return rows


def main():
    directory, path, coverage = wrapper.read_config(ROOT)
    path.parent.mkdir(parents=True, exist_ok=True)
    summary = path.with_name("full.json")
    summary.unlink(missing_ok=True)
    path.unlink(missing_ok=True)
    wrapper.write_phpunit_config(ROOT, directory)
    tests = wrapper.run_initial_tests(Namespace(php="php"), ROOT, coverage)
    dropped = wrapper.drop_unmapped_covering_tests(coverage)
    status, _ = wrapper.run_infection(
        ["php", "include/vendor/bin/infection", "--configuration=infection.json5", "--with-uncovered",
         "--with-timeouts", "--threads=1", "--skip-initial-tests", f"--coverage={coverage}",
         "--no-interaction", "--no-ansi", "--show-mutations=max"], ROOT)
    if status:
        raise wrapper.ToolFailure(f"Infection exited with {status}")
    report = wrapper.load_report(path)
    rows = summarize(report)
    evidence = {"revision": wrapper.git(ROOT, "rev-parse", "HEAD").strip(),
                "tests": tests, "unmappedChildEntries": dropped, "counts": report["stats"], "scores": rows}
    summary.write_text(json.dumps(evidence, indent=2) + "\n")
    print(summary.read_text())
    return int(any(row["status"] == "failed" for row in rows.values()))


if __name__ == "__main__":
    sys.exit(main())
