# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Checks the raw output ratchet against small trees, the way CI runs it."""
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / 'raw_output_inventory.py'
BASELINE = 'tests/security/baselines/raw_output.baseline.tsv'
HEADER = 'file\tkind\tcount\n'

TREE = {
    'templates/page.html.twig': '<p>{{ title }}</p>\n{{ body|raw }}\n{{ footer | raw }}\n',
    'templates/clean.html.twig': '{# a note #}\n{% autoescape \'js\' %}{{ value }}{% endautoescape %}\n',
    'src/Controller.php': "<?php\n$html = new \\Twig\\Markup($trusted, 'UTF-8');\n",
}
BASE_BASELINE = HEADER + 'src/Controller.php\tmarkup\t1\ntemplates/page.html.twig\traw-filter\t2\n'


def git(root, *args):
    subprocess.run(['git', '-C', str(root), *args], check=True, capture_output=True)


def write(root, files):
    for name, text in files.items():
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text)


def run(changes=None, baseline=BASE_BASELINE, base_baseline=BASE_BASELINE, base=True, check=True):
    with tempfile.TemporaryDirectory(prefix='raw-output-') as directory:
        root = Path(directory)
        git(root, 'init', '-q')
        git(root, 'config', 'user.email', 'test@example.invalid')
        git(root, 'config', 'user.name', 'test')
        git(root, 'config', 'commit.gpgsign', 'false')
        write(root, TREE)
        if base_baseline is not None:
            write(root, {BASELINE: base_baseline})
        git(root, 'add', '-A')
        git(root, 'commit', '-q', '--allow-empty', '-m', 'base')
        write(root, changes or {})
        target = root / BASELINE
        if baseline is None:
            target.unlink(missing_ok=True)
        else:
            write(root, {BASELINE: baseline})
        args = [sys.executable, str(SCRIPT), '--root', str(root)]
        if check:
            args.append('--check')
        if base:
            args += ['--base', 'HEAD']
        return subprocess.run(args, capture_output=True, text=True)


class RawOutputInventoryTest(unittest.TestCase):
    def assertFails(self, result, *needles):
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        for needle in needles:
            self.assertIn(needle, result.stderr)

    def test_equal_counts_pass(self):
        result = run()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('3 uses in 2 files match the baseline', result.stdout)

    def test_new_use_fails_and_is_named(self):
        result = run({'templates/page.html.twig': TREE['templates/page.html.twig'] + '{{ more|raw }}\n'})
        self.assertFails(result, 'templates/page.html.twig raw-filter: 3 uses, baseline allows 2',
                         'templates/page.html.twig:2, templates/page.html.twig:3, templates/page.html.twig:4')

    def test_a_frame_document_is_refused_outside_the_plugin_tab(self):
        frame = '<iframe srcdoc="{{ html }}"></iframe>\n'
        profile = 'templates/identity_access/account_profile.html.twig'
        self.assertEqual(0, run({profile: frame}).returncode)
        self.assertFails(run({profile: frame * 2}), profile + ' srcdoc: 2 uses, PLUGIN_FRAMES allows 1')
        self.assertFails(run({'templates/device.html.twig': frame}), 'templates/device.html.twig srcdoc: 1 uses, PLUGIN_FRAMES allows 0')
        self.assertFails(run({'src/Frame.php': "<?php\n$attributes = ['srcdoc' => $html];\n"}), 'src/Frame.php srcdoc')

    def test_new_file_and_each_kind_fail(self):
        cases = {
            'templates/new.html.twig': ('{% autoescape false %}{{ x }}{% endautoescape %}', 'autoescape-false'),
            'templates/trim.html.twig': ('{%- autoescape false -%}{{ x }}{% endautoescape %}', 'autoescape-false'),
            'templates/apply.html.twig': ('{% apply raw %}{{ x }}{% endapply %}', 'apply-raw'),
            'templates/filter.html.twig': ('{% filter raw %}{{ x }}{% endfilter %}', 'apply-raw'),
            'templates/split.html.twig': ('{{ x|\n   raw }}', 'raw-filter'),
            'src/Short.php': ('<?php\nuse Twig\\Markup;\n$m = new Markup($x, "UTF-8");\n', 'markup'),
            'src/Filter.php': ("<?php\nnew TwigFilter('x', $f, ['is_safe' => ['html']]);\n", 'is-safe'),
            'src/Callback.php': ("<?php\nnew TwigFilter('x', $f, [\"is_safe_callback\" => $c]);\n", 'is-safe'),
            'src/Attribute.php': ("<?php\n#[AsTwigFilter('x', isSafe: ['html'])]\n", 'is-safe'),
            'lib/legacy.php': ("<?php\n$m = new \\Twig\\Markup($x, 'UTF-8');\n", 'markup'),
            'templates/closed.html.twig': ("{{ '{#' }}{{ x|raw }}{{ '#}' }}", 'raw-filter'),
            'templates/comment.html.twig': ('{# {{ x|raw }} #}', 'raw-filter'),
            'templates/paren.html.twig': ('{% autoescape (false) %}{{ x }}{% endautoescape %}', 'autoescape-false'),
            'templates/quoted.html.twig': ("{% autoescape 'false' %}{{ x }}{% endautoescape %}", 'autoescape-false'),
            'templates/bare.html.twig': ('{% autoescape %}{{ x }}{% endautoescape %}', 'autoescape-false'),
            'templates/page.html': ('{{ x|raw }}', 'raw-filter'),
            'src/Alias.php': ('<?php\nuse Twig\\Markup as M;\n', 'markup'),
            'src/Options.php': ("<?php\n$options['is_safe'] = ['html'];\n", 'is-safe'),
            'src/Escaper.php': ("<?php\n$runtime->setEscaper('html', $identity);\n", 'escaper'),
            'config/packages/twig.yaml': ('twig:\n    autoescape: false\n', 'escaper'),
            'templates/tilde.html.twig': ('{%~ autoescape false %}{{ x }}{% endautoescape %}', 'autoescape-false'),
            'templates/tilde_apply.html.twig': ('{%~ apply raw %}{{ x }}{% endapply %}', 'apply-raw'),
            'src/Grouped.php': ('<?php\nuse Twig\\{Markup as M};\n', 'markup'),
            'src/Env.php': ("<?php\n$twig = new Environment($loader, ['autoescape' => false]);\n", 'escaper'),
            'config/packages/twig.php': ('<?php\n$twig->autoescape(false);\n', 'escaper'),
            'src/FromString.php': ("<?php\n$twig->createTemplate($source);\n", 'escaper'),
        }
        for name, (text, kind) in cases.items():
            with self.subTest(name=name):
                self.assertFails(run({name: text}), '%s %s: 1 uses, baseline allows 0 (%s:' % (name, kind, name))

    def test_strategies_and_excluded_trees_do_not_count(self):
        result = run({
            'templates/js.html.twig': '{% autoescape "js" %}{{ x }}{% endautoescape %}\n',
            'tests/Fixture.php': "<?php\nnew \\Twig\\Markup('x', 'UTF-8');\n",
            'include/vendor/twig/Markup.php': "<?php\nnew Markup('x', 'UTF-8');\n",
            'node_modules/a.twig': '{{ x|raw }}',
            'docs/raw_text.txt': '{{ x|raw }}',
        })
        self.assertEqual(0, result.returncode, result.stderr)

    def test_falling_count_fails_until_the_baseline_is_lowered(self):
        changes = {'templates/page.html.twig': '{{ body|raw }}\n'}
        self.assertFails(run(changes), 'templates/page.html.twig raw-filter: 1 uses, baseline still allows 2; lower it')
        lowered = HEADER + 'src/Controller.php\tmarkup\t1\ntemplates/page.html.twig\traw-filter\t1\n'
        self.assertEqual(0, run(changes, baseline=lowered).returncode)

    def test_raising_the_baseline_fails_against_the_base(self):
        changes = {'templates/page.html.twig': TREE['templates/page.html.twig'] + '{{ more|raw }}\n'}
        raised = HEADER + 'src/Controller.php\tmarkup\t1\ntemplates/page.html.twig\traw-filter\t3\n'
        self.assertFails(run(changes, baseline=raised), 'templates/page.html.twig raw-filter: baseline raised from 2 to 3')
        self.assertEqual(0, run(changes, baseline=raised, base=False).returncode)

    def test_named_plugin_hook_output_may_join_the_baseline_up_to_its_count(self):
        hooks = 'templates/platform/utilities.html.twig'
        two = {hooks: '{{ page.before|raw }}\n{{ page.after|raw }}\n'}
        self.assertFails(run(two), hooks + ' raw-filter: 2 uses, baseline allows 0')
        self.assertEqual(0, run(two, baseline=BASE_BASELINE + hooks + '\traw-filter\t2\n').returncode)
        three = {hooks: two[hooks] + '{{ page.more|raw }}\n'}
        self.assertFails(run(three, baseline=BASE_BASELINE + hooks + '\traw-filter\t3\n'),
                         hooks + ' raw-filter: baseline raised from 0 to 3')
        support = 'templates/platform/system_diagnostics.html.twig'
        tabs = {support: '{{ extensions.tabs|raw }}\n{{ extensions.versionRows|raw }}\n'}
        self.assertEqual(0, run(tabs, baseline=BASE_BASELINE + support + '\traw-filter\t2\n').returncode)
        other = {hooks: '{% autoescape false %}{{ page.before }}{% endautoescape %}\n'}
        self.assertFails(run(other, baseline=BASE_BASELINE + hooks + '\tautoescape-false\t1\n'),
                         hooks + ' autoescape-false: baseline raised from 0 to 1')

    def test_missing_or_malformed_baseline_fails(self):
        self.assertFails(run(baseline=None), 'raw_output.baseline.tsv')
        self.assertFails(run(base_baseline=None), 'cannot read tests/security/baselines/raw_output.baseline.tsv at HEAD')
        for text, needle in (
            ('file\tcount\n', 'does not start with the file/kind/count header'),
            (HEADER + 'a.twig\tunknown\t1\n', 'line 2 is malformed'),
            (HEADER + 'a.twig\traw-filter\t0\n', 'line 2 is malformed'),
            (HEADER + 'a.twig\traw-filter\t1\na.twig\traw-filter\t1\n', 'line 3 repeats a.twig raw-filter'),
        ):
            with self.subTest(needle=needle):
                self.assertFails(run(baseline=text, base=False), needle)

    def test_inventory_output_refreshes_the_baseline(self):
        result = run(check=False, base=False)
        self.assertEqual(BASE_BASELINE, result.stdout)

    def test_repository_matches_its_baseline(self):
        result = subprocess.run([sys.executable, str(SCRIPT), '--check'], capture_output=True, text=True)
        self.assertEqual(0, result.returncode, result.stderr)


if __name__ == '__main__':
    unittest.main()
