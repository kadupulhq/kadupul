#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Count the places that switch off Twig autoescaping and hold them to a baseline.

Twig encodes every value for its output context unless a template or the PHP
that feeds it says the value is already safe. Each such place is counted per
file and kind:

  raw-filter        `|raw` in a template
  autoescape-false  an `{% autoescape %}` tag other than a quoted strategy
                    such as `{% autoescape 'js' %}`
  apply-raw         `{% apply raw %}` or the older `{% filter raw %}`
  markup            `new Markup(...)`, `new \\Twig\\Markup(...)` or an alias
                    of Twig\\Markup in PHP
  is-safe           an `is_safe`/`isSafe` (or callback) option on a Twig
                    filter or function in PHP
  escaper           an escaper, default strategy or `autoescape` option
                    changed in PHP or configuration, or a template created
                    from a string at run time

Templates are *.twig files and every file under a templates/ directory.
Everything is matched as text, comments included: a template comment can be
closed early by a string, so it is not trusted to hide anything. Delete an
unused use rather than comment it out. Matching is textual, so a name split
across a concatenation is not seen; review covers that.

The committed baseline is the allowlist. A count above it, or a file or kind
it does not list, fails and names each use. A count below it also fails until
the baseline is lowered, so removed uses cannot leave headroom for new ones.
An iframe `srcdoc` turns an escaped value back into live markup. Those uses are
held to PLUGIN_FRAMES here rather than to the baseline.
With --base, the baseline itself may not allow more than it did at REF, except
for the plugin hook output named in PLUGIN_HOOK_OUTPUT.

Usage:
  raw_output_inventory.py                 print the inventory (refreshes the baseline when redirected)
  raw_output_inventory.py --check [--base REF] [--root DIR] [--baseline PATH]
"""

import argparse
import csv
import io
import os
import re
import subprocess
import sys
from pathlib import Path

BASELINE = "tests/security/baselines/raw_output.baseline.tsv"
HEADER = ["file", "kind", "count"]
REFRESH = "python3 tests/security/raw_output_inventory.py > " + BASELINE
# Third-party, generated and test trees. Tests may render raw on purpose.
EXCLUDED_DIRS = {".git", "node_modules", "var", "cache", "tests"}
EXCLUDED_PATHS = ("include/vendor/",)

TWIG_PATTERNS = {
    "raw-filter": re.compile(r"\|\s*raw\b"),
    "autoescape-false": re.compile(r"\{%[-~]?\s*autoescape\b(?!\s*(['\"])(?!false\1)[a-z_]+\1\s*[-~]?%\})"),
    "apply-raw": re.compile(r"\{%[-~]?\s*(?:apply|filter)\s+raw\b"),
}
PHP_PATTERNS = {
    "markup": re.compile(r"\bnew\s+\\?(?:Twig\\)?Markup\s*\(|\bMarkup\s+as\b"),
    "is-safe": re.compile(r"""['"]is_safe(?:_callback)?['"]|\bisSafe(?:Callback)?\s*:"""),
    "escaper": re.compile(r"\b(?:setEscaper|setDefaultStrategy|setSafeClasses|addSafeClass|createTemplate)\s*\("
                          r"|['\"]autoescape['\"]\s*=>|->\s*autoescape\s*\("),
}
CONFIG_PATTERNS = {
    "escaper": re.compile(r"^\s*autoescape(?:_service(?:_method)?)?\s*:", re.M),
}
# Plugins are trusted in-process code, and their legacy hooks return HTML. A
# migrated page that keeps such a hook has to print that HTML unescaped, so
# its baseline entry may be added, up to the count here, after adoption. Each
# entry names the template and the hooks it prints; nothing else may rise.
PLUGIN_HOOK_OUTPUT = {
    # utilities_action and utilities_array before the menu, utilities_list inside it.
    ("templates/platform/utilities.html.twig", "raw-filter"): 2,
    # utilities_tab in the Technical Support tab list, custom_version_info ahead of the version row.
    ("templates/platform/system_diagnostics.html.twig", "raw-filter"): 2,
}

# A plugin's own profile tab, printed by auth_profile_run_action.
PLUGIN_FRAMES = {"templates/identity_access/account_profile.html.twig": 1}
SRCDOC = re.compile(r"\bsrcdoc\s*=|['\"]srcdoc['\"]", re.I)


def uses(relative, text):
    """[(kind, line)] for one file."""
    if relative.endswith(".twig") or relative.startswith("templates/") or "/templates/" in relative:
        patterns = TWIG_PATTERNS
    elif relative.endswith(".php"):
        patterns = PHP_PATTERNS
    elif relative.startswith("config/") and relative.endswith((".yaml", ".yml")):
        patterns = CONFIG_PATTERNS
    else:
        return []
    found = []
    for kind, pattern in patterns.items():
        for match in pattern.finditer(text):
            found.append((kind, text.count("\n", 0, match.start()) + 1))
    return sorted(found)


def uses_possible(relative):
    return (relative.endswith((".twig", ".php")) or relative.startswith("templates/") or "/templates/" in relative
            or (relative.startswith("config/") and relative.endswith((".yaml", ".yml"))))


def files_of(root):
    """(relative path, text) of every file that could hold a use."""
    for directory, dirs, files in os.walk(root):
        relative_dir = Path(directory).relative_to(root).as_posix()
        prefix = "" if relative_dir == "." else relative_dir + "/"
        dirs[:] = sorted(
            name for name in dirs
            if not (prefix == "" and name in EXCLUDED_DIRS)
            and not (prefix + name + "/").startswith(EXCLUDED_PATHS)
        )
        for name in sorted(files):
            relative = prefix + name
            if not uses_possible(relative):
                continue
            text = (Path(directory) / name).read_text(encoding="utf-8", errors="replace")
            yield relative, text


def scan(root):
    """{(file, kind): [lines]} for the whole tree."""
    inventory = {}
    for relative, text in files_of(root):
        for kind, line in uses(relative, text):
            inventory.setdefault((relative, kind), []).append(line)
    return inventory


def frame_problems(root):
    problems = []
    for relative, text in files_of(root):
        lines = [text.count("\n", 0, match.start()) + 1 for match in SRCDOC.finditer(text)]
        limit = PLUGIN_FRAMES.get(relative, 0)
        if len(lines) > limit:
            where = ", ".join("%s:%d" % (relative, line) for line in lines)
            problems.append("%s srcdoc: %d uses, PLUGIN_FRAMES allows %d (%s)" % (relative, len(lines), limit, where))
    return problems


def render(inventory):
    out = io.StringIO()
    writer = csv.writer(out, delimiter="\t", lineterminator="\n")
    writer.writerow(HEADER)
    for (relative, kind), lines in sorted(inventory.items()):
        writer.writerow([relative, kind, len(lines)])
    return out.getvalue()


def parse(text, origin):
    reader = csv.reader(io.StringIO(text), delimiter="\t")
    if next(reader, None) != HEADER:
        raise ValueError("%s does not start with the %s header" % (origin, "/".join(HEADER)))
    counts = {}
    kinds = set(TWIG_PATTERNS) | set(PHP_PATTERNS) | set(CONFIG_PATTERNS)
    for number, row in enumerate(reader, start=2):
        if len(row) != 3 or row[1] not in kinds or not re.fullmatch(r"[1-9][0-9]*", row[2]):
            raise ValueError("%s line %d is malformed" % (origin, number))
        key = (row[0], row[1])
        if key in counts:
            raise ValueError("%s line %d repeats %s %s" % (origin, number, row[0], row[1]))
        counts[key] = int(row[2])
    return counts


def base_text(root, ref, path):
    result = subprocess.run(
        ["git", "-C", str(root), "show", "%s:%s" % (ref, path)],
        capture_output=True, text=True,
    )
    if result.returncode != 0:
        # A missing base baseline must not read as no limit.
        raise ValueError("cannot read %s at %s: %s" % (path, ref, result.stderr.strip()))
    return result.stdout


def check(inventory, allowed):
    problems = []
    for key in sorted(set(inventory) | set(allowed)):
        relative, kind = key
        lines = inventory.get(key, [])
        limit = allowed.get(key, 0)
        if len(lines) > limit:
            where = ", ".join("%s:%d" % (relative, line) for line in lines)
            problems.append("%s %s: %d uses, baseline allows %d (%s)" % (relative, kind, len(lines), limit, where))
        elif len(lines) < limit:
            problems.append("%s %s: %d uses, baseline still allows %d; lower it with `%s`" % (
                relative, kind, len(lines), limit, REFRESH))
    return problems


def compare(base, head):
    return [
        "%s %s: baseline raised from %d to %d" % (relative, kind, base.get((relative, kind), 0), count)
        for (relative, kind), count in sorted(head.items())
        if count > max(base.get((relative, kind), 0), PLUGIN_HOOK_OUTPUT.get((relative, kind), 0))
    ]


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--root", default=Path(__file__).resolve().parents[2], type=Path)
    parser.add_argument("--baseline", default=BASELINE)
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--base", help="git revision whose baseline is the ceiling")
    args = parser.parse_args(argv)
    inventory = scan(args.root)
    if not args.check:
        sys.stdout.write(render(inventory))
        return 0
    try:
        allowed = parse((args.root / args.baseline).read_text(), args.baseline)
        problems = check(inventory, allowed) + frame_problems(args.root)
        if args.base:
            problems += compare(parse(base_text(args.root, args.base, args.baseline), args.baseline + "@" + args.base), allowed)
    except (OSError, ValueError) as error:
        print("raw output: %s" % error, file=sys.stderr)
        return 1
    for problem in problems:
        print("raw output: %s" % problem, file=sys.stderr)
    if problems:
        print("Let Twig escape the value, or render trusted markup from a template; see docs/adr/0014-security-architecture-guardrails.md.", file=sys.stderr)
        return 1
    print("raw output: %d uses in %d files match the baseline" % (
        sum(len(lines) for lines in inventory.values()), len({relative for relative, _ in inventory})))
    return 0


if __name__ == "__main__":
    sys.exit(main())
