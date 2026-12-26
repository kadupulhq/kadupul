"""Replay the same named PHP function cases against Cacti 1.2.31 and Kadupul."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from argparse import Namespace
import hashlib
import json
import subprocess
import sys
import uuid

from check import HERE, ROOT, unique

sys.path.insert(0, str(HERE.parent / "Behavior"))
import harness

LEGACY = "1e8eaca26b84b128c39ce8cc8ece42d7ff76aac1"
RESULTS = ROOT / "var/migration"
# Keep failures and diagnostics from masking the rest of a function's inputs.
INDIVIDUAL = {"padleft", "CactiErrorHandler", "CactiShutdownHandler", "determine_display_log_entry", "tail_file"}


def reference(fixture):
    """Use the tagged tree's bundled vendor, schema and installer in a separate project."""
    fixture.compose("up", "-d", "--build", "--wait", "db", "web", timeout=1200)
    directory = "/tmp/cacti"
    fixture.command("mkdir", "-m", "0700", directory, check=True)
    with subprocess.Popen(["git", "archive", LEGACY], cwd=ROOT, stdout=subprocess.PIPE) as archive:
        subprocess.run([*fixture.dc, "exec", "-T", "-u", "www-data", "web", "tar", "-x", "-C", directory],
                       stdin=archive.stdout, check=True)
        if archive.wait():
            raise RuntimeError("historical archive failed")
    fixture.command("cp", "/var/www/html/include/config.php", directory + "/include/config.php", check=True)
    fixture.command("mkdir", "-p", *[directory + "/" + name for name in (
        "log", "rra", "cache/boost", "cache/mibcache", "cache/realtime", "cache/spikekill")], check=True)
    schema = subprocess.check_output(["git", "show", LEGACY + ":cacti.sql"], cwd=ROOT)
    fixture.sql(schema.decode())
    result = fixture.command("php", directory + "/cli/install_cacti.php", "--accept-eula", "--install",
                             "--mode=1", "--automationmode=0")
    if result["exit"]:
        raise RuntimeError("historical installation failed")
    return directory, hashlib.sha256(schema).hexdigest()


def observe(fixture, directory, cases, side):
    def probe(name, extra):
        result = fixture.command("env", "BEHAVIOR_APP_ROOT=" + directory,
                                 "BEHAVIOR_CASE_DIR=/harness/function_cases",
                                 "timeout", "--kill-after=2", "3" if name == "padleft" else "30",
                                 "php", "-d", "auto_prepend_file=/harness/errors.php", "/harness/probe.php", "function", name, *extra)
        if result["exit"] in (124, 137):
            raise TimeoutError("probe timeout")
        if "Unknown function " + name + " in " in result["stderr"]:
            raise RuntimeError("Unknown function " + name)
        if result["stderr"]:
            raise RuntimeError("probe emitted diagnostics")
        return harness.parse_function_probe(name, result)

    records = {}
    failures = {}
    for name, spec in cases.items():
        if name in INDIVIDUAL:
            # Historical padleft can loop indefinitely. A timed-out process must
            # neither hide later cases nor hold a connection open in the guest.
            for case in spec["cases"]:
                try:
                    result = probe(name, ["--case", case["id"]])
                    if result["function"] != name or [c["id"] for c in result["cases"]] != [case["id"]]:
                        raise ValueError("invalid individual probe")
                    value = harness.normalize_function_record(result)
                    entry = records.setdefault(name, dict(signature=value["signature"], cases=[]))
                    if value["signature"] != entry["signature"]:
                        raise ValueError("signature changed")
                    entry["cases"].extend(value["cases"])
                except TimeoutError:
                    failures[name + "." + case["id"]] = side + " timeout"
                except (RuntimeError, ValueError, subprocess.SubprocessError) as error:
                    reason = "diagnostic output" if "emitted diagnostics" in str(error) else "probe failed"
                    failures[name + "." + case["id"]] = reason
            continue
        try:
            records[name] = harness.normalize_function_record(harness.capture_function(name, spec, probe))
        except (TimeoutError, RuntimeError, ValueError, subprocess.SubprocessError) as error:
            reason = "missing " + side + " function" if "Unknown function " + name in str(error) else "probe failed"
            failures[name] = reason
            print(side, name, reason, flush=True)
    return records, failures


def compare(cases, legacy, modern, differences=None):
    # Only the JSON envelope has unordered fields. The harness codec stores
    # PHP arrays as ordered lists of typed pairs, including numeric keys.
    rows = {}
    for name, spec in cases.items():
        expected = harness.restore_function_defaults(json.loads(
            (harness.function_golden_root("kadupul", "8.4") / (name + ".json")).read_text(), object_pairs_hook=unique))
        records = [legacy.get(name), modern.get(name), expected]
        labels = [case["id"] for case in spec["cases"]]
        if len(set(labels)) != len(labels) or not labels:
            raise ValueError(f"duplicate or empty cases in {name}")
        for index, record in enumerate(records):
            if name in INDIVIDUAL and index < 2:
                continue
            if record is not None and [case["id"] for case in record["cases"]] != labels:
                raise ValueError(f"missing or reordered cases in {name}")
        observed = []
        for record in records:
            items = (record or {}).get("cases", [])
            by_id = {case["id"]: case for case in items}
            if len(items) != len(by_id) or list(by_id) != [label for label in labels if label in by_id]:
                raise ValueError(f"duplicate, unexpected or reordered case in {name}")
            observed.append(by_id)
        for label in labels:
            key = f"function.{name}.{label}@mariadb:10.11"
            if key in rows:
                raise ValueError(f"duplicate pair {key}")
            if any(label not in by_id for by_id in observed):
                rows[key] = "blocked"
                continue
            values = [harness.canonical([record["signature"], by_id[label]])
                      for record, by_id in zip(records, observed, strict=True)]
            rows[key] = ("regression" if values[1] != values[2] else
                         "unresolved" if values[0] != values[1] else "agreement")
            if differences is not None and rows[key] != "agreement":
                # Report changed fields without exporting session values or raw error text.
                fields = set().union(*(by_id[label].keys() for by_id in observed))
                changed = [field for field in sorted(fields) if len({
                    harness.canonical([field in record[label], record[label].get(field)]) for record in observed
                }) > 1]
                if len({harness.canonical(record["signature"]) for record in records}) > 1:
                    changed.append("signature")
                differences[key] = {"fields": changed, "sha256": {
                    role: hashlib.sha256(value.encode()).hexdigest()
                    for role, value in zip(("legacy", "modern", "expected"), values, strict=True)
                }}
    digest = hashlib.sha256("\n".join(sorted(rows)).encode()).hexdigest()
    if len(rows) != 1460 or digest != "e8c676b25a2aaff64e8540370233e452ec4b3e160011c58f5b234ea2f304cde2":
        raise ValueError("function inventory changed")
    return rows


def main():
    (RESULTS / "functions.json").unlink(missing_ok=True)
    cases = harness.load_function_cases(harness.FUNCTION_CASES)
    args = Namespace(project="kadu-reference-" + uuid.uuid4().hex[:12], target="cacti-1.2.31")
    fixture = harness.Harness(args)
    try:
        directory, schema = reference(fixture)
        version = fixture.command("php", "-r", "echo PHP_VERSION;", check=True)["stdout"]
        legacy, failures = observe(fixture, directory, cases, "legacy")
    finally:
        fixture.compose("down", "--volumes", "--remove-orphans", timeout=120)
    RESULTS.mkdir(parents=True, exist_ok=True)
    args = Namespace(project="kadu-candidate-" + uuid.uuid4().hex[:12], target="kadupul", only=None,
                     keep=False, update_golden=False, application_root=ROOT)
    candidate = harness.Harness(args)
    try:
        candidate.setup()
        current = candidate.command("php", "-r", "echo PHP_VERSION;", check=True)["stdout"]
        if current != version or not version.startswith("8.4."):
            raise RuntimeError("incompatible PHP runtimes")
        # Match the existing function harness's cold first request in this fresh container.
        candidate.command("mv", "var/cache/prod", "var/cache/installer-warm", check=True)
        modern, modern_failures = observe(candidate, "/var/www/html", cases, "modern")
    finally:
        if candidate.setup_started:
            candidate.compose("down", "--volumes", "--remove-orphans", timeout=120)
    differences = {}
    rows = compare(cases, legacy, modern, differences)
    report = dict(legacy=LEGACY, schema=schema, modern=harness.source_provenance(), php=version,
                  failures={"legacy": failures, "modern": modern_failures}, differences=differences, rows=rows)
    (RESULTS / "functions.json").write_text(json.dumps(report, indent=2) + "\n")
    print({status: list(rows.values()).count(status) for status in set(rows.values())})
    return int(set(rows.values()) != {"agreement"})


if __name__ == "__main__":
    sys.exit(main())
