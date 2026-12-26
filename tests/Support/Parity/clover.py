"""Compare identical production source lines across two complete unit runs."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path
import subprocess
import time
import defusedxml.ElementTree as ET

from check import ROOT
from metrics import START

CHILD = "src/Inventory/Infrastructure/Symfony/Controller/DeviceMaintenanceController.php"


def parse(path, root, since):
    tree = ET.parse(path).getroot()
    if tree.tag != "coverage" or not since <= int(tree.attrib["generated"]) <= path.stat().st_mtime <= time.time():
        raise ValueError("stale or invalid Clover report")
    sources = {}
    for node in tree.iter("file"):
        file = Path(node.attrib["name"]).resolve()
        relative = file.relative_to(root).as_posix()
        if not file.is_file() or relative in sources or relative.startswith("include/vendor/"):
            raise ValueError(f"invalid coverage source {relative}")
        # The audit-client producer appends its recorder as well as audited code.
        if relative == "tests/Fixtures/audit-client-coverage.php":
            continue
        if relative.startswith("tests/"):
            raise ValueError("unexpected test source in production coverage")
        limit = file.read_bytes().count(b"\n") + 1
        lines = {}
        for line in node.iter("line"):
            if line.get("type") != "stmt":
                continue
            number, count = int(line.attrib["num"]), int(line.attrib["count"])
            if number in lines or not 1 <= number <= limit or count < 0:
                raise ValueError(f"invalid line in {relative}")
            lines[number] = count > 0
        sources[relative] = lines
    if not sources or not any(sources.get(CHILD, {}).values()):
        raise ValueError("missing device child production coverage")
    scope = json.dumps({key: sorted(value) for key, value in sources.items()}, sort_keys=True)
    if hashlib.sha256(scope.encode()).hexdigest() != "3f35407c62afcfdb4dc18e80fbb1af6b8f7440ac60e8158beb7d7f1449b1674d":
        raise ValueError("incomplete or incompatible PCOV unit inventory")
    return sources


def compare(before, after):
    if not before or set(before) != set(after):
        raise ValueError("Clover file inventory changed")
    files = {}
    totals = {}
    for file, old in sorted(before.items()):
        new = after[file]
        if set(old) != set(new):
            raise ValueError(f"executable lines changed for {file}")
        lost = [line for line in sorted(old) if old[line] and not new[line]]
        gained = [line for line in sorted(new) if new[line] and not old[line]]
        group = "/".join(file.split("/")[:2]) if file.startswith("src/") else file.split("/")[0] if "/" in file else "root"
        counts = dict(lines=len(old), before=sum(old.values()), after=sum(new.values()))
        totals.setdefault(group, Counter()).update(counts)
        files[file] = dict(**counts, lost=lost, gained=gained)
    return {"subsystems": totals, "files": files, "lost": sum(len(row["lost"]) for row in files.values())}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--baseline-root", type=Path, required=True)
    for role in ("baseline", "current"):
        parser.add_argument("--" + role, type=Path, required=True)
        parser.add_argument("--" + role + "-since", type=int, required=True)
    args = parser.parse_args()
    origin = args.baseline_root.resolve()
    if subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=origin, text=True).strip() != START:
        raise ValueError("incorrect baseline checkout")
    before = parse(args.baseline, origin, args.baseline_since)
    after = parse(args.current, ROOT, args.current_since)
    for name in before:
        if (origin / name).read_bytes() != (ROOT / name).read_bytes():
            raise ValueError(f"cannot compare modified source {name}")
    data = compare(before, after)
    data["reports"] = [hashlib.sha256(path.read_bytes()).hexdigest() for path in (args.baseline, args.current)]
    target = ROOT / "var/migration/line-comparison.json"
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(data, indent=2) + "\n")
    print(f"{len(before)} files, {data['lost']} lost lines. See {target}")
    return int(data["lost"] > 0)


if __name__ == "__main__":
    raise SystemExit(main())
