"""Exact comparisons for migration evidence. Never substitute zero for missing data."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import hashlib
import json
import os
import subprocess
import argparse
from pathlib import Path
import tempfile
import defusedxml.ElementTree as ET

from check import ROOT

START = "bafbd55327e73abd4e79d5b2cabf951f460a4618"


def ratio(hit, total, threshold):
    if type(hit) is not int or type(total) is not int or not 0 <= hit <= total or not total:
        raise ValueError("missing or invalid measurement")
    if 100 * hit < threshold * total:
        raise ValueError(f"{hit}/{total} below {threshold}%")


def additions(previous, current):
    if not all(isinstance(rows, list) and len(rows) == len(set(rows)) for rows in (previous, current)):
        raise ValueError("expected unique finding identities")
    return sorted(set(current) - set(previous))


def services(base):
    paths = set(subprocess.check_output(
        ["git", "diff", "--name-only", "--no-renames", "--diff-filter=A", base, "--", "src"],
        cwd=ROOT, text=True).splitlines())
    paths.update(subprocess.check_output(
        ["git", "ls-files", "--others", "--exclude-standard", "--", "src"], cwd=ROOT, text=True).splitlines())
    return {p: hashlib.sha256((ROOT / p).read_bytes()).hexdigest()
            for p in paths if p.endswith(".php") and "/Domain/" in p}


def nothing_to_measure(record):
    """A file such as a pure enum: the report counts no executable line and no branch.

    An enum loaded before coverage starts, for example one named in a Pest data set,
    has no branch data and fails the gate. Use a plain value in the data set and
    build the case inside the test.
    """
    return all(len(pair) == 2 and all(type(n) is int and n == 0 for n in pair)
               for pair in (record["lines"], record["branches"]))


def coverage(expected, evidence):
    if set(evidence) != set(expected):
        raise ValueError("coverage scope mismatch")
    for name, digest in expected.items():
        record = evidence[name]
        if record["sha256"] != digest or record["driver"] != "xdebug":
            raise ValueError(f"{name}: stale or incompatible branch coverage")
        if nothing_to_measure(record):
            continue
        ratio(*record["lines"], 95)
        ratio(*record["branches"], 90)


def mutation(stats, threshold):
    for field in ("killedByStaticAnalysisCount", "errorCount", "syntaxErrorCount", "timeOutCount", "skippedCount", "ignoredCount"):
        if stats[field] != 0:
            raise ValueError(f"incomplete mutation report: {field}")
    counts = [stats[key] for key in ("killedCount", "escapedCount", "notCoveredCount")]
    if any(type(n) is not int or n < 0 for n in counts) or sum(counts) != stats["totalMutantsCount"]:
        raise ValueError("mutation outcomes do not reconcile")
    ratio(counts[0], sum(counts), threshold)


def measurements(index, expected):
    """Read php-code-coverage XML totals from the same Pest run for both measures."""
    namespace = "{https://schema.phpunit.de/coverage/1.0}"
    tree = ET.parse(index).getroot()
    build = tree.find(namespace + "build")
    project = tree.find(namespace + "project")
    if (build is None or project is None or build.get("branchCoverage") != "true"
            or build.find(namespace + "driver").get("name") != "Xdebug"):
        raise ValueError("Xdebug branch coverage required")
    if not any(test.get("status") == "success" for test in project.iter(namespace + "test")):
        raise ValueError("empty service test run")
    source = Path(project.attrib["source"]).resolve()
    results = {}
    for item in project.iter(namespace + "file"):
        href = item.attrib["href"]
        if not href.endswith(".php.xml"):
            continue
        path = (source / href[:-4]).resolve()
        key = path.relative_to(ROOT).as_posix()
        if key not in expected:
            continue
        content = path.read_bytes()
        # PHPUnit writes this legacy file identifier in its XML. The independent
        # SHA-256 inventory below is the source integrity check.
        # php-code-coverage/src/Report/Xml/Facade.php uses File::sha1() for hash.
        report_id = hashlib.sha1(content, usedforsecurity=False).hexdigest()  # nosemgrep: python.lang.security.insecure-hash-algorithms.insecure-hash-algorithm-sha1
        if (key in results or item.attrib["hash"] != report_id
                or expected[key] != hashlib.sha256(content).hexdigest()):
            raise ValueError(f"duplicate or stale coverage for {key}")
        totals = item.find(namespace + "totals")
        lines = totals.find(namespace + "lines")
        branches = totals.find(namespace + "branches")
        if lines is None or branches is None:
            raise ValueError(f"{key}: no line or branch totals in the coverage report")
        results[key] = dict(sha256=expected[key], driver="xdebug",
                            lines=[int(lines.attrib["executed"]), int(lines.attrib["executable"])],
                            branches=[int(branches.attrib["tested"]), int(branches.attrib["count"])])
    if not results or results.keys() != expected.keys():
        raise ValueError("service coverage missing files")
    return results


def service_configuration(expected):
    """Run the full Symfony suite, instrumenting exactly the files measured by this gate."""
    config = ET.parse(ROOT / "phpunit-symfony.xml")
    include = config.find("source/include")
    if include is None or not expected:
        raise ValueError("missing domain coverage scope")
    include.clear()
    for path in sorted(expected):
        source = include.makeelement("file", {})
        source.text = path
        include.append(source)
    # Ignored code reports no lines and no branches, which would read as nothing to measure.
    report = config.find("coverage")
    if report is None:
        report = include.makeelement("coverage", {})
        config.getroot().append(report)
    report.set("disableCodeCoverageIgnore", "true")
    return config


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--list", action="store_true")
    args = parser.parse_args()
    expected = services(START)
    if args.list:
        print(len(expected))
        return
    target = ROOT / "var/migration/services.json"
    target.unlink(missing_ok=True)
    if not expected:
        print("No new domain files in this migration. Line and branch gates are not applicable.")
        return
    head = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    # Keep bootstrap and test paths relative to the original configuration.
    with (tempfile.TemporaryDirectory(prefix="kadupul-service-") as folder,
          tempfile.NamedTemporaryFile(dir=ROOT, suffix=".xml") as config):
        service_configuration(expected).write(config, encoding="utf-8")
        config.flush()
        reports = []
        if directory := os.environ.get("SYMFONY_REPORT_DIR"):
            reports = ["--log-events-text", Path(directory) / "symfony.events",
                       "--log-junit", Path(directory) / "symfony.xml"]
        subprocess.run(["php", "-d", "auto_prepend_file=tests/Support/Parity/domain_coverage.php",
                        "tests/vendor/bin/pest", "--test-directory=.", "--configuration", config.name,
                        "--fail-on-empty-test-suite", "--branch-coverage", "--coverage-xml", folder,
                        "--fail-on-warning", "--fail-on-risky", "--fail-on-incomplete", *reports], cwd=ROOT, check=True)
        files = measurements(Path(folder) / "index.xml", expected)
    if services(START) != expected or subprocess.check_output(
            ["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip() != head:
        raise ValueError("service scope changed during measurement")
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(dict(revision=head, complete=True, files=files), indent=2) + "\n")
    coverage(expected, files)


if __name__ == "__main__":
    main()
