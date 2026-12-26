"""Reconcile original PHPUnit methods and providers with live Pest discovery."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import tempfile
import defusedxml.ElementTree as ET

ROOT = Path(__file__).resolve().parents[2]
BASE = Path(__file__).with_name("phpunit-cases.json")
PEST = BASE.with_name("pest-cases.json")
CONFIGS = ("symfony", "legacy", "database", "unit-coverage", "aggregate", "parallel", "rrd-window", "tools")


def generated(method):
    words = re.sub("_+", " ", method[4:])
    words = re.sub(r"(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])|(?<=[A-Za-z])(?=[0-9]{2,})", " ", words)
    return "__pest_evaluable_" + "_".join(
        word if re.fullmatch("[A-Z]{2,}[0-9]*", word) else word.lower() for word in words.strip().split(" ")
    )


def discovery(path):
    methods = {}
    for case in ET.parse(path).getroot()[0]:
        name = case.attrib["name"]
        if not name.startswith("P\\"):
            raise ValueError(f"unconverted class {name}")
        file = "tests/" + name[2:].replace("\\", "/") + ".php"
        for test in case:
            method, _, label = test.attrib["id"].partition("#")
            methods.setdefault((file.casefold(), test.attrib["name"]), []).append((method, label))
    if not methods:
        raise ValueError(f"empty discovery in {path}")
    return methods


def collect(folder):
    for suite in CONFIGS:
        command = ["php", "-d", "memory_limit=2G", "vendor/bin/pest", "--test-directory=.", "--fail-on-empty-test-suite"]
        if suite == "tools":
            command.extend(["--no-configuration", "--bootstrap", "../include/vendor/autoload.php", "tools/PestInventoryTest.php"])
        else:
            config = {"symfony": "../phpunit-symfony", "legacy": "phpunit-spikekill",
                      "unit-coverage": "phpunit-coverage"}.get(suite, "phpunit-" + suite)
            command.extend(["-c", config + ".xml"])
        subprocess.run(command + ["--list-tests-xml", str(folder / (suite + ".xml"))], cwd=ROOT / "tests", check=True)


def separate(folder, mapping):
    # These source tests cannot share the global bootstrap of a directory run.
    # Select only files that produced a nonempty list in an individual process.
    inventory = json.loads((ROOT / "docs/testing/pest-discovery.json").read_text())["separateDiscovery"]
    seen = set()
    for file, record in inventory.items():
        if not record.get("after"):
            continue
        path = Path(file)
        if path.parts[0] != "tests" or ".." in path.parts or not file.endswith("Test.php"):
            raise ValueError(f"invalid separate selector {file}")
        report = folder / path.with_suffix(".xml").name
        subprocess.run(["php", "vendor/bin/pest", "--test-directory=.", "--no-configuration",
                        "--bootstrap", "bootstrap-unit.php", "--fail-on-empty-test-suite",
                        "--list-tests-xml", str(report), str(path.relative_to("tests"))],
                       cwd=ROOT / "tests", check=True)
        actual = [method + ("#" + key if key else "")
                  for rows in discovery(report).values() for method, key in rows]
        if actual != record["ids"] or seen.intersection(actual):
            raise ValueError(f"changed separate discovery for {file}")
        seen.update(actual)
        if record["before"]:
            mapping.update({case: case for case in actual})
    if len(seen) != 207 or len(mapping) != 21113:
        raise ValueError("incomplete separate discovery")


def original_variants(labels, found):
    # Named datasets may grow as templates ship. Preserve every frozen name
    # exactly once, independently of directory enumeration order.
    if labels and all(label and not label.isdecimal() for label in labels):
        by_key = {key: (method, key) for method, key in found}
        if len(by_key) != len(found):
            raise ValueError("duplicate provider label")
        try:
            return [by_key[f'dataset "{label}"'] for label in labels]
        except KeyError as error:
            raise ValueError(f"missing provider label {error}") from error
    return found


def reconcile(folder, manifest):
    lists = {suite: discovery(folder / (suite + ".xml")) for suite in CONFIGS}
    mapped = {}
    for file, (original_class, suites, methods) in manifest.items():
        for method, labels in methods.items():
            for suite in suites:
                found = lists[suite].get((file.casefold(), generated(method)), [])
                found = original_variants(labels, found)
                if len(found) != len(labels):
                    raise ValueError(f"{suite}: lost or extra cases for {file}::{method}")
                for old, (new, key) in zip(labels, found, strict=True):
                    if old.isdecimal():
                        if not key:
                            raise ValueError(f"missing numbered variant of {method}")
                    elif key != (f'dataset "{old}"' if old else ""):
                        raise ValueError(f"{suite}: provider {method}#{old} became {key}")
                    source = original_class + "::" + method + ("#" + old if old else "")
                    target = new + ("#" + key if key else "")
                    if mapped.setdefault(source, target) != target:
                        raise ValueError(f"conflicting mappings for {source}")
    if len(mapped) != 14977 or len(set(mapped.values())) != len(mapped):
        raise ValueError("incomplete or ambiguous case map")
    if hashlib.sha256(PEST.read_bytes()).hexdigest() != "7f1462df6afa4f6c93b56b49fcb229aa10cae1666e436f21de99b6518bc1533f":
        raise ValueError("original Pest discovery changed")
    current = {suite: {method + ("#" + key if key else "")
                       for rows in by_method.values() for method, key in rows}
               for suite, by_method in lists.items()}
    for case, suites in json.loads(PEST.read_text()).items():
        for suite in suites:
            if case not in current[suite]:
                raise ValueError(f"{suite}: existing Pest case missing: {case}")
        mapped[case] = case
    if len(mapped) != 20915 or len(set(mapped.values())) != len(mapped):
        raise ValueError("duplicate or incomplete combined discovery")
    return mapped


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--reports", type=Path)
    parser.add_argument("--output", type=Path, default=ROOT / "var/migration/discovery.json")
    args = parser.parse_args()
    if hashlib.sha256(BASE.read_bytes()).hexdigest() != "a6f38fee30f20e24d76d4f935c9d4f5ee3514b4f3b8b6268ab5d32a7fbead26f":
        raise ValueError("original PHPUnit discovery changed")
    with tempfile.TemporaryDirectory() as temp:
        folder = args.reports or Path(temp)
        if not args.reports:
            collect(folder)
        mapping = reconcile(folder, json.loads(BASE.read_text()))
        separate(Path(temp), mapping)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    # A numbered dataset can keep its size while changing its order.
    encoded = (json.dumps(mapping, sort_keys=True, indent=2) + "\n").encode()
    if hashlib.sha256(encoded).hexdigest() != "43183292f60a7c97691164eadfc20c417263279acf46a683c017af8cb2089a57":
        raise ValueError("an original case now maps to a different Pest variant")
    args.output.write_bytes(encoded)
    print(len(mapping), "original cases mapped to Pest in", args.output)


if __name__ == "__main__":
    main()
