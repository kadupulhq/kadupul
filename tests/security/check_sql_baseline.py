#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Keep the string-built SQL baseline shrink-only and the rule switched on.

PHPStan already fails on a finding the baseline does not list and, with
reportUnmatchedIgnoredErrors, on an entry nothing matches any more. What it
cannot see is the baseline being edited to admit a new finding, the finding
being moved into the general baseline or an inline ignore, or the rule being
unregistered. This script checks those:

- phpstan.neon registers the rule, includes the dedicated baseline and keeps
  reportUnmatchedIgnoredErrors on;
- the dedicated baseline holds only kadupul.dynamicSql entries, and nothing
  else in the PHPStan configuration, the general baseline or src/ names that
  identifier or ignores errors without naming one;
- with --parameters, the configuration PHPStan resolves (every include)
  analyses exactly src/, excludes nothing, and ignores kadupul.dynamicSql
  only through the dedicated baseline's entries; an ignore without an
  identifier may not match any message the rule emits;
- with --base, no (path, message) entry is new or has a higher count than
  at the base revision.

Usage:
  check_sql_baseline.py [--root DIR] [--base REF] [--parameters JSON [--php PHP]]
"""

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

IDENTIFIER = "kadupul.dynamicSql"
RULE = "Kadupul\\Tools\\PHPStan\\Rules\\LiteralSqlRule"
CONFIG = "phpstan.neon"
BASELINE = "phpstan-sql-baseline.neon"
GENERAL_BASELINE = "phpstan-baseline.neon"
# An identifier-less inline ignore silences every rule on its line.
BLANKET_IGNORE = re.compile(r"@phpstan-ignore-(?:line|next-line)\b")
ENTRY_KEYS = ("message", "identifier", "count", "path")


def parse_baseline(text):
    """Map (path, message) to count. Raise ValueError on anything unexpected."""
    entries = {}
    current = None
    in_list = False
    for number, raw in enumerate(text.splitlines(), start=1):
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        if line == "parameters:" and raw == line:
            continue
        if line == "ignoreErrors:" and not in_list:
            in_list = True
            continue
        if not in_list:
            raise ValueError("%s line %d: unexpected %r" % (BASELINE, number, line))
        if line == "-":
            current = _close(current, entries, number)
            current = {}
            continue
        match = re.fullmatch(r"(\w+): (.+)", line)
        if current is None or match is None or match.group(1) not in ENTRY_KEYS or match.group(1) in current:
            raise ValueError("%s line %d: unexpected %r" % (BASELINE, number, line))
        current[match.group(1)] = match.group(2)
    _close(current, entries, None)
    if not in_list:
        raise ValueError("%s has no ignoreErrors list" % BASELINE)
    return entries


def _close(entry, entries, number):
    if entry is None:
        return None
    where = "entry ending before line %d" % number if number else "last entry"
    if set(entry) != set(ENTRY_KEYS):
        raise ValueError("%s %s: needs exactly %s" % (BASELINE, where, ", ".join(ENTRY_KEYS)))
    if entry["identifier"] != IDENTIFIER:
        raise ValueError("%s %s: identifier %s does not belong here" % (BASELINE, where, entry["identifier"]))
    if not re.fullmatch(r"[1-9][0-9]*", entry["count"]):
        raise ValueError("%s %s: count %r is not a positive integer" % (BASELINE, where, entry["count"]))
    key = (entry["path"], entry["message"])
    if key in entries:
        raise ValueError("%s %s: duplicate entry for %s" % (BASELINE, where, entry["path"]))
    entries[key] = int(entry["count"])
    return None


def section_items(config, key):
    """The `- item` lines of a top-level NEON list, skipping comments."""
    items = []
    inside = False
    for raw in config.splitlines():
        if raw and not raw[0].isspace() and not raw.startswith("#"):
            inside = raw.rstrip() == key + ":"
            continue
        line = raw.strip()
        if inside and line.startswith("- "):
            items.append(line[2:].strip())
    return items


def check_config(root):
    problems = []
    config = (root / CONFIG).read_text()
    if BASELINE not in section_items(config, "includes"):
        problems.append("%s does not include %s" % (CONFIG, BASELINE))
    if RULE not in section_items(config, "rules"):
        problems.append("%s does not register %s" % (CONFIG, RULE))
    if not re.search(r"^\s+reportUnmatchedIgnoredErrors: true\s*$", config, re.M):
        problems.append("%s must keep reportUnmatchedIgnoredErrors: true" % CONFIG)
    for name in (CONFIG, GENERAL_BASELINE):
        if IDENTIFIER in (root / name).read_text():
            problems.append("%s names %s; only %s may list it" % (name, IDENTIFIER, BASELINE))
    for path in sorted((root / "src").rglob("*.php")):
        text = path.read_text(errors="replace")
        relative = path.relative_to(root).as_posix()
        if IDENTIFIER in text:
            problems.append("%s ignores %s inline" % (relative, IDENTIFIER))
        if BLANKET_IGNORE.search(text):
            problems.append("%s has an identifier-less @phpstan-ignore" % relative)
    # An ignore-error extension drops errors without naming them in
    # ignoreErrors, so none may be registered.
    for path in sorted(root.glob("*.neon*")) + sorted((root / "tools").rglob("*.neon*")):
        if "ignoreErrorExtension" in path.read_text(errors="replace"):
            problems.append("%s registers a phpstan.ignoreErrorExtension" % path.relative_to(root).as_posix())
    return problems


def neon_string(value):
    """Decode the single-quoted NEON scalars PHPStan writes into baselines."""
    if len(value) >= 2 and value[0] == value[-1] == "'":
        return value[1:-1].replace("''", "'")
    return value


def load_parameters(path):
    """PHPStan's `dump-parameters --json` output. It writes regex backslashes
    unescaped (`\\<`), which is not JSON, so those are doubled first."""
    text = Path(path).read_text()
    text = re.sub(r'\\(\\|["/bfnrtu])?', lambda m: m.group(0) if m.group(1) else "\\\\", text)
    return json.loads(text)


# The same check run in PHP, so ignore patterns are matched with PCRE, the
# engine PHPStan uses. Prints every pattern that matches a message the rule
# can emit.
MATCHER = r"""
require $argv[1];
$rule = new ReflectionClass(Kadupul\Tools\PHPStan\Rules\LiteralSqlRule::class);
$template = 'SQL passed to %s::%s() is built from a runtime value%s. Bind values as parameters (ArrayParameterType for IN lists) and take identifiers from a literal allowlist.';
$reasons = ['', ' (its arguments are unpacked)', ' (the method name is dynamic)', ' (it is taken as a callable)',
    ' (it is called through a callable array)', ' (the table name is not literal)', ' (a column name is not literal)'];
$messages = [];
foreach (['STATEMENT_SINKS', 'FRAGMENT_SINKS', 'IDENTIFIER_SINKS'] as $constant) {
    foreach ($rule->getConstant($constant) as $class => $methods) {
        foreach ([...$methods, '?'] as $method) {
            foreach ($reasons as $reason) {
                $messages[] = sprintf($template, $class, $method, $reason);
            }
        }
    }
}
// Method names in real messages keep the case written in the source, so each
// pattern is also tried case-insensitively.
$caseless = static function (string $pattern): ?string {
    $open = $pattern[0] ?? '';
    $close = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$open] ?? $open;
    $end = strrpos($pattern, $close);

    return $open === '' || $end === false || $end === 0 ? null : substr($pattern, 0, $end + 1) . 'i' . substr($pattern, $end + 1);
};
foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $pattern) {
    foreach ($messages as $message) {
        $matched = @preg_match($pattern, $message);
        $insensitive = $caseless($pattern);
        if ($matched === 0 && $insensitive !== null) {
            $matched = @preg_match($insensitive, $message);
        }
        if ($matched === false) {
            echo "invalid\t", $pattern, "\n";
            break;
        }
        if ($matched === 1) {
            echo "matches\t", $pattern, "\n";
            break;
        }
    }
}
"""


def matching_patterns(root, patterns, php):
    if not patterns:
        return []
    # The checked tree's rule, so CI can run the base revision's copy of this
    # script against the head tree.
    autoload = root / "include" / "vendor" / "autoload.php"
    if not autoload.is_file():
        autoload = Path(__file__).resolve().parents[2] / "include" / "vendor" / "autoload.php"
    result = subprocess.run([php, "-r", MATCHER, str(autoload)], input=json.dumps(patterns),
                            capture_output=True, text=True)
    if result.returncode != 0:
        raise ValueError("cannot match ignore patterns: %s" % result.stderr.strip())
    return [line.split("\t", 1) for line in result.stdout.splitlines()]


def check_resolved(root, parameters, head, php):
    """Check the configuration PHPStan actually resolves, includes and all."""
    problems = []
    analysed = [Path(path).resolve() for path in parameters.get("analysedPathsFromConfig", [])]
    if analysed != [(root / "src").resolve()]:
        problems.append("PHPStan must analyse exactly src/, not %s" % [str(path) for path in analysed])
    excluded = parameters.get("excludePaths") or {}
    if any(excluded.values()) if isinstance(excluded, dict) else excluded:
        problems.append("PHPStan excludes paths: %s" % json.dumps(excluded))
    if parameters.get("reportUnmatchedIgnoredErrors") is not True:
        problems.append("resolved reportUnmatchedIgnoredErrors is not true")

    ours = {}
    unscoped = []
    for entry in parameters.get("ignoreErrors", []):
        if isinstance(entry, str):
            unscoped.append(entry)
            continue
        identifiers = entry.get("identifiers") or ([entry["identifier"]] if "identifier" in entry else [])
        if IDENTIFIER in identifiers:
            try:
                path = Path(entry["path"]).resolve().relative_to(root.resolve()).as_posix()
            except (KeyError, ValueError):
                problems.append("an ignoreErrors entry for %s has no path under the project" % IDENTIFIER)
                continue
            key = (path, entry.get("message", ""))
            ours[key] = ours.get(key, 0) + int(entry.get("count", 0) or 0)
            if entry.get("count") is None or set(entry) - {"identifier", "message", "count", "path"}:
                problems.append("an ignoreErrors entry for %s in %s is not a baseline entry" % (IDENTIFIER, path))
            continue
        if identifiers:
            continue
        if "rawMessage" in entry:
            if "SQL passed to" in entry["rawMessage"]:
                problems.append("an identifier-less ignoreErrors entry hides %s" % entry["rawMessage"])
            continue
        messages = entry.get("messages") or ([entry["message"]] if "message" in entry else [])
        if not messages:
            problems.append("an ignoreErrors entry without a message or identifier: %s" % json.dumps(entry))
        unscoped += messages
    for verdict, pattern in matching_patterns(root, unscoped, php):
        problems.append("ignoreErrors pattern %s %s rule messages" % (
            pattern, "matches" if verdict == "matches" else "is invalid and may hide"))
    expected = {(path, neon_string(message)): count for (path, message), count in head.items()}
    if ours != expected:
        extra = sorted(set(ours.items()) - set(expected.items()))
        problems.append("%s is ignored outside %s: %s" % (IDENTIFIER, BASELINE, extra[:3] or "entries differ"))
    return problems


def base_text(root, ref):
    result = subprocess.run(
        ["git", "-C", str(root), "show", "%s:%s" % (ref, BASELINE)],
        capture_output=True, text=True,
    )
    if result.returncode != 0:
        # A missing base baseline must not read as an empty allowance that
        # every entry exceeds, nor as no limit at all.
        raise ValueError("cannot read %s at %s: %s" % (BASELINE, ref, result.stderr.strip()))
    return result.stdout


def compare(base, head):
    problems = []
    for (path, message), count in sorted(head.items()):
        allowed = base.get((path, message))
        if allowed is None:
            problems.append("%s: new baseline entry %s" % (path, message))
        elif count > allowed:
            problems.append("%s: count rose from %d to %d for %s" % (path, allowed, count, message))
    return problems


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--root", default=Path(__file__).resolve().parents[2], type=Path)
    parser.add_argument("--base", help="git revision whose baseline is the ceiling")
    parser.add_argument("--parameters", help="JSON from `phpstan dump-parameters --json -c phpstan.neon`")
    parser.add_argument("--php", default="php")
    args = parser.parse_args(argv)
    root = args.root
    try:
        head = parse_baseline((root / BASELINE).read_text())
        problems = check_config(root)
        if args.parameters:
            problems += check_resolved(root, load_parameters(args.parameters), head, args.php)
        if args.base:
            problems += compare(parse_baseline(base_text(root, args.base)), head)
    except (OSError, ValueError) as error:
        print("string-built SQL baseline: %s" % error, file=sys.stderr)
        return 1
    for problem in problems:
        print("string-built SQL baseline: %s" % problem, file=sys.stderr)
    if problems:
        print("Bind values and allowlist identifiers instead; see docs/adr/0014-security-architecture-guardrails.md.", file=sys.stderr)
        return 1
    print("string-built SQL baseline: %d findings in %d files, none new" % (
        sum(head.values()), len({path for path, _ in head})))
    return 0


if __name__ == "__main__":
    sys.exit(main())
