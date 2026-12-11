# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Checks that the string-built SQL baseline can only shrink and stay enforced.

Each case commits a base tree in a scratch repository, changes the working
tree, and runs the script the way CI does.
"""
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / 'check_sql_baseline.py'
MESSAGE = "'#^SQL passed to PDO\\:\\:query\\(\\) is built from a runtime value\\.$#'"

CONFIG = """includes:
    - phpstan-baseline.neon
    # Only shrinks.
    - phpstan-sql-baseline.neon

rules:
    - Kadupul\\Tools\\PHPStan\\Rules\\LiteralSqlRule

parameters:
    level: max
    reportUnmatchedIgnoredErrors: true
"""

GENERAL = """parameters:
\tignoreErrors:
\t\t-
\t\t\tmessage: '#^Other\\.$#'
\t\t\tidentifier: argument.type
\t\t\tcount: 1
\t\t\tpath: src/A.php
"""


def baseline(*entries, identifier='kadupul.dynamicSql'):
    text = '# header\nparameters:\n\tignoreErrors:\n'
    for path, count in entries:
        text += '\t\t-\n\t\t\tmessage: %s\n\t\t\tidentifier: %s\n\t\t\tcount: %s\n\t\t\tpath: %s\n\n' % (
            MESSAGE, identifier, count, path)
    return text


BASE = {
    'phpstan.neon': CONFIG,
    'phpstan-baseline.neon': GENERAL,
    'phpstan-sql-baseline.neon': baseline(('src/A.php', 2), ('src/B.php', 1)),
    'src/A.php': '<?php\n',
}


def git(root, *args):
    subprocess.run(['git', '-C', str(root), *args], check=True, capture_output=True)


PHP = os.environ.get('PHP', 'php')
RULE_MESSAGE = '#^SQL passed to PDO\\:\\:query\\(\\) is built from a runtime value\\.$#'


def parameters(root, *extra, **overrides):
    entries = [
        {'message': RULE_MESSAGE, 'identifier': 'kadupul.dynamicSql', 'count': 2, 'path': str(root / 'src/A.php')},
        {'message': RULE_MESSAGE, 'identifier': 'kadupul.dynamicSql', 'count': 1, 'path': str(root / 'src/B.php')},
        {'message': '#^Other\\<x\\>\\.$#', 'identifier': 'argument.type', 'count': 1, 'path': str(root / 'src/A.php')},
        *extra,
    ]
    resolved = {
        'analysedPathsFromConfig': [str(root / 'src')],
        'excludePaths': {'analyseAndScan': [], 'analyse': []},
        'reportUnmatchedIgnoredErrors': True,
        'ignoreErrors': entries,
    }
    resolved.update(overrides)
    # PHPStan writes regex backslashes unescaped; reproduce that.
    return json.dumps(resolved).replace('\\\\<', '\\<').replace('\\\\>', '\\>')


def run(changes, base=BASE, base_ref='HEAD', resolved=None):
    with tempfile.TemporaryDirectory(prefix='sql-baseline-') as directory:
        root = Path(directory)
        git(root, 'init', '-q')
        git(root, 'config', 'user.email', 'test@example.invalid')
        git(root, 'config', 'user.name', 'test')
        git(root, 'config', 'commit.gpgsign', 'false')
        for name, text in base.items():
            (root / name).parent.mkdir(parents=True, exist_ok=True)
            (root / name).write_text(text)
        git(root, 'add', '-A')
        git(root, 'commit', '-q', '-m', 'base')
        for name, text in changes.items():
            (root / name).parent.mkdir(parents=True, exist_ok=True)
            (root / name).write_text(text)
        args = [sys.executable, str(SCRIPT), '--root', str(root)]
        if resolved is not None:
            (root / 'parameters.json').write_text(resolved(root))
            args += ['--parameters', str(root / 'parameters.json'), '--php', PHP]
        if base_ref is not None:
            args += ['--base', base_ref]
        return subprocess.run(args, capture_output=True, text=True)


class SqlBaselineTest(unittest.TestCase):
    def assertPasses(self, result):
        self.assertEqual(0, result.returncode, result.stderr)

    def assertFails(self, result, *needles):
        self.assertEqual(1, result.returncode, result.stdout)
        for needle in needles:
            self.assertIn(needle, result.stderr)

    def test_unchanged_baseline_passes(self):
        result = run({})
        self.assertPasses(result)
        self.assertIn('3 findings in 2 files', result.stdout)

    def test_falling_count_and_removed_entry_pass(self):
        self.assertPasses(run({'phpstan-sql-baseline.neon': baseline(('src/A.php', 1))}))

    def test_new_entry_fails_and_names_the_file(self):
        result = run({'phpstan-sql-baseline.neon': baseline(('src/A.php', 2), ('src/B.php', 1), ('src/C.php', 1))})
        self.assertFails(result, 'src/C.php: new baseline entry')

    def test_raised_count_fails(self):
        result = run({'phpstan-sql-baseline.neon': baseline(('src/A.php', 3), ('src/B.php', 1))})
        self.assertFails(result, 'src/A.php: count rose from 2 to 3')

    def test_missing_base_baseline_fails(self):
        base = dict(BASE)
        del base['phpstan-sql-baseline.neon']
        result = run({'phpstan-sql-baseline.neon': baseline(('src/A.php', 1))}, base=base)
        self.assertFails(result, 'cannot read phpstan-sql-baseline.neon at HEAD')

    def test_without_base_only_the_tree_is_checked(self):
        self.assertPasses(run({'phpstan-sql-baseline.neon': baseline(('src/Z.php', 9))}, base_ref=None))

    def test_foreign_identifier_fails(self):
        result = run({'phpstan-sql-baseline.neon': baseline(('src/A.php', 1), identifier='argument.type')})
        self.assertFails(result, 'identifier argument.type does not belong here')

    def test_malformed_entries_fail(self):
        for text, needle in (
            (baseline(('src/A.php', 0)), "count '0' is not a positive integer"),
            (baseline(('src/A.php', 1), ('src/A.php', 1)), 'duplicate entry for src/A.php'),
            (baseline(('src/A.php', 1)).replace('\t\t\tidentifier: kadupul.dynamicSql\n', ''), 'needs exactly'),
            (baseline(('src/A.php', 1)) + '\t\t\treportUnmatched: false\n', 'unexpected'),
            ('parameters:\n', 'has no ignoreErrors list'),
            ('includes:\n', 'unexpected'),
        ):
            with self.subTest(needle=needle):
                self.assertFails(run({'phpstan-sql-baseline.neon': text}), needle)

    def test_moving_a_finding_out_of_the_dedicated_baseline_fails(self):
        moved = GENERAL + '\t\t-\n\t\t\tmessage: x\n\t\t\tidentifier: kadupul.dynamicSql\n\t\t\tcount: 1\n\t\t\tpath: src/C.php\n'
        self.assertFails(run({'phpstan-baseline.neon': moved}), 'phpstan-baseline.neon names kadupul.dynamicSql')
        ignored = CONFIG + '    ignoreErrors:\n        - identifier: kadupul.dynamicSql\n'
        self.assertFails(run({'phpstan.neon': ignored}), 'phpstan.neon names kadupul.dynamicSql')

    def test_inline_ignores_in_src_fail(self):
        self.assertFails(
            run({'src/C.php': '<?php\n$db->fetchOne($sql); // @phpstan-ignore kadupul.dynamicSql\n'}),
            'src/C.php ignores kadupul.dynamicSql inline')
        self.assertFails(
            run({'src/D.php': '<?php\n// @phpstan-ignore-next-line\n$db->fetchOne($sql);\n'}),
            'src/D.php has an identifier-less @phpstan-ignore')

    def test_switching_the_rule_off_fails(self):
        cases = {
            'does not register': CONFIG.replace('    - Kadupul\\Tools\\PHPStan\\Rules\\LiteralSqlRule\n', ''),
            'does not include phpstan-sql-baseline.neon': CONFIG.replace('    - phpstan-sql-baseline.neon\n', ''),
            'must keep reportUnmatchedIgnoredErrors: true': CONFIG.replace(': true', ': false'),
        }
        for needle, config in cases.items():
            with self.subTest(needle=needle):
                self.assertFails(run({'phpstan.neon': config}), needle)

    def test_resolved_configuration_matching_the_baseline_passes(self):
        result = run({}, resolved=parameters)
        self.assertEqual(0, result.returncode, result.stderr)

    def test_resolved_configuration_tampering_fails(self):
        cases = {
            'is ignored outside phpstan-sql-baseline.neon': lambda root: parameters(root, {
                'identifier': 'kadupul.dynamicSql', 'message': RULE_MESSAGE, 'count': 1, 'path': str(root / 'src/C.php')}),
            'is not a baseline entry': lambda root: parameters(root, {
                'identifiers': ['kadupul.dynamicSql'], 'path': str(root / 'src/A.php')}),
            'has no path under the project': lambda root: parameters(root, {'identifier': 'kadupul.dynamicSql'}),
            'matches rule messages': lambda root: parameters(root, {'message': '#^SQL passed to#'}),
            'fetchOne': lambda root: parameters(root, {'message': '#Connection\\:\\:fetchOne\\(\\)#'}),
            'EXECUTEQUERY': lambda root: parameters(root, {'messages': ['{EXECUTEQUERY}']}),
            'is invalid and may hide': lambda root: parameters(root, {'messages': ['#(#']}),
            'without a message or identifier': lambda root: parameters(root, {'path': str(root / 'src')}),
            'hides SQL passed to': lambda root: parameters(root, {'rawMessage': 'SQL passed to PDO::query()'}),
            'PHPStan excludes paths': lambda root: parameters(root, excludePaths={'analyse': [str(root / 'src/A.php')]}),
            'must analyse exactly src/': lambda root: parameters(root, analysedPathsFromConfig=[str(root / 'src/Safe')]),
            'resolved reportUnmatchedIgnoredErrors is not true': lambda root: parameters(root, reportUnmatchedIgnoredErrors=False),
        }
        for needle, resolved in cases.items():
            with self.subTest(needle=needle):
                self.assertFails(run({}, resolved=resolved), needle)

    def test_ignore_error_extensions_fail(self):
        extension = 'services:\n    - class: X\n      tags: [phpstan.ignoreErrorExtension]\n'
        self.assertFails(run({'tools/phpstan/extra.neon': extension}), 'tools/phpstan/extra.neon registers')

    def test_unrelated_ignores_pass(self):
        resolved = lambda root: parameters(root, '#^Unrelated message\\.$#', {'rawMessage': 'Other.'},
                                           {'messages': ['#^Call to an undefined method#']})
        result = run({}, resolved=resolved)
        self.assertEqual(0, result.returncode, result.stderr)

    def test_repository_baseline_passes(self):
        result = subprocess.run([sys.executable, str(SCRIPT)], capture_output=True, text=True)
        self.assertPasses(result)


if __name__ == '__main__':
    unittest.main()
