"""Compare independently specified cases in fresh PHP processes."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
SEED = 12345


def unique(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError(f"duplicate key {key}")
        result[key] = value
    return result


def strict(value):
    return json.dumps(value, allow_nan=False, ensure_ascii=False)


def verify(expected, observations):
    if set(observations) != {"legacy", "modern"}:
        raise ValueError("both implementations must execute")
    states = []
    for side, record in observations.items():
        if set(record) != {"value", "before", "after"}:
            raise ValueError(f"{side} missing or unexpected fields")
        if strict(record["value"]) != strict(expected):
            raise ValueError(f"{side} violates oracle")
        if strict(record["before"]) != strict(record["after"]):
            raise ValueError(f"{side} changed read-only state")
        states.append(strict(record["before"]))
    if states[0] != states[1]:
        raise ValueError("initial states differ")


def inventory(contracts):
    cases = {}
    for contract, spec in contracts.items():
        for name, inputs, expected in spec["scenarios"]:
            for engine in spec["backends"]:
                key = f"{contract}.{name}@{engine}"
                if key in cases:
                    raise ValueError(f"duplicate {key}")
                cases[key] = (contract, inputs, expected, engine)
    frozen = (HERE / "required.txt").read_bytes()
    if hashlib.sha256(frozen).hexdigest() != "9852ec01a32ab4d4f22daa183cc8d8ee1657d389163f98bebb7b3e960ca7a2b1":
        raise ValueError("required pair inventory changed")
    required = frozen.decode().splitlines()
    if not cases or sorted(cases) != required:
        raise ValueError("required migration scope changed")
    return cases


def verify_updates(inputs, commands, side):
    prefix = ["update", "sample.rrd"]
    if side == "legacy":
        prefix.append("--skip-past-updates")
    prefix.extend(["--template", "speed"])
    points = []
    for args in commands:
        if args[:len(prefix)] != prefix or len(args) <= len(prefix):
            raise ValueError(f"{side} unexpected update arguments: {commands}")
        points.extend(args[len(prefix):])
    expected = [f"{second}:{'U' if reading is None else reading}" for second, reading in sorted(inputs)]
    if points != expected:
        raise ValueError(f"{side} incorrect update stream: {commands}")


def graph_points(commands, directory):
    """Execute each actual command, preserving the implementation's batching."""
    def tool(*args):
        run = subprocess.run([os.environ.get("RRDTOOL_TEST_BINARY", "rrdtool"), *args],
                             cwd=directory, env=dict(PATH=os.environ["PATH"], TZ="UTC", LC_ALL="C", TMPDIR=directory),
                             capture_output=True, text=True, timeout=10)
        if run.returncode or run.stderr:
            raise ValueError(f"rrdtool {args[0]} failed or emitted diagnostics")
        return run.stdout

    archive = Path(directory) / "sample.rrd"
    if archive.read_bytes() != b"fixture":
        raise ValueError("unexpected RRD fixture")
    archive.unlink()
    tool("create", "sample.rrd", "--start", "1000000500", "--step", "300",
         "DS:speed:GAUGE:300:U:U", "RRA:AVERAGE:0.5:1:16")
    for args in commands:
        tool(*args)
    output = tool("xport", "--start", "1000000500", "--end", "1000002300", "--step", "300",
                  "DEF:s=sample.rrd:speed:AVERAGE", "CDEF:d=s,2,*", "XPORT:d:doubled", "--showtime", "--json")
    if list(Path(directory).iterdir()) != [archive] or not archive.is_file():
        raise ValueError("unexpected graph files")
    export = json.loads(output, object_pairs_hook=unique)
    if export["meta"]["step"] != 300 or export["meta"]["legend"] != ["doubled"]:
        raise ValueError("unexpected graph metadata")
    return export["data"]


def probe(contract, side, inputs, source, engine):
    with tempfile.TemporaryDirectory(prefix="kadupul-pair-") as directory:
        request = [contract, side, inputs, source if side == "legacy" else "", engine]
        result = subprocess.run(
            ["php", str(HERE / "probe.php")], cwd=directory, timeout=30,
            env=dict(os.environ, TZ="UTC", TMPDIR=directory),
            input=strict(request), text=True, capture_output=True,
        )
        if result.returncode or result.stderr:
            # Exceptions can include DSNs. Never export child diagnostics verbatim.
            raise ValueError(f"{side} child exit {result.returncode}, stderr bytes {len(result.stderr)}")
        record = json.loads(result.stdout, object_pairs_hook=unique)
        if contract == "rrd.graph":
            commands = record["value"]
            verify_updates(inputs, commands, side)
            record["value"] = graph_points(commands, directory)
        return record


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--backend", default="php")
    parser.add_argument("--case")
    args = parser.parse_args()
    contracts = json.loads((HERE / "contracts.json").read_text(), object_pairs_hook=unique)
    cases = inventory(contracts)
    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    failures = 0
    executed = 0
    for key, (contract, inputs, expected, engine) in cases.items():
        if engine != args.backend or (args.case and args.case != key):
            continue
        executed += 1
        entry = contracts[contract]["legacy"].split("#")[0]
        legacy = entry.split(":")[0] if ":" in entry else revision
        result = dict(id=key, seed=SEED, backend=engine, legacy_sha=legacy, modern_sha=revision,
                      inputs=inputs, expected=expected, observations={},
                      replay=f"mise exec -- python tests/Support/Parity/check.py --backend {engine} --case {key}")
        try:
            source = subprocess.check_output(["git", "show", entry], cwd=ROOT, text=True) if ":" in entry else ""
            for side in ("legacy", "modern"):
                try:
                    result["observations"][side] = probe(contract, side, inputs, source, engine)
                except (OSError, ValueError, subprocess.SubprocessError) as error:
                    result.setdefault("errors", {})[side] = str(error)
            if "errors" in result:
                raise ValueError("one or both probes failed")
            verify(expected, result["observations"])
            result["status"] = "passed"
        except (OSError, ValueError, subprocess.SubprocessError) as error:
            failures += 1
            result.update(status="unresolved", reason=str(error))
        print(strict(result))
    if not executed or failures:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
