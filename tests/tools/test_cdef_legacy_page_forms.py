# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Keep the HTTP fixture's successful controls faithful to rendered forms."""
import json
import os
import subprocess
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'Symfony'))
from cdef_legacy_page_scenarios import REQUIRED_CHECKS, RenderedForm, verify_page_head


class RenderedFormTest(unittest.TestCase):
    def parse(self, source):
        parser = RenderedForm()
        parser.feed(source)
        return parser.forms

    def test_checkbox_defaults_and_unsuccessful_controls(self):
        forms = self.parse('<form><input name="explicit" type="checkbox" checked value="2">'
                           '<input name="default" type="checkbox" checked>'
                           '<input name="radio" type="radio" checked>'
                           '<input name="unchecked" type="checkbox">'
                           '<input name="disabled" disabled value="x">'
                           '<input name="submit" type="submit" value="x"></form>')
        self.assertEqual([{'explicit': '2', 'default': 'on', 'radio': 'on'}], forms)

    def test_distinct_forms_do_not_overwrite_each_other(self):
        self.assertEqual([{'id': '1'}, {'id': '2'}], self.parse(
            '<form><input name="id" value="1"></form><form><input name="id" value="2"></form>'))

    def test_select_ignores_disabled_options_and_groups(self):
        self.assertEqual([{'choice': '2'}], self.parse(
            '<form><select name="choice"><option value="0" disabled selected>Zero</option>'
            '<optgroup disabled><option value="1" selected>One</option></optgroup>'
            '<option value="2">Two</option><option value="3">Three</option></select></form>'))

    def test_textarea_retains_decoded_unicode(self):
        self.assertEqual([{'text': 'é & two\nlines'}], self.parse(
            '<form><textarea name="text">é &amp; two\nlines</textarea></form>'))

    def test_repeated_controls_fail_instead_of_dropping_a_value(self):
        with self.assertRaisesRegex(RuntimeError, 'Repeated successful'):
            self.parse('<form><input name="id" value="1"><input name="id" value="2"></form>')

    def test_unsupported_select_shapes_fail_closed(self):
        for source in ('<form><select name="ids" multiple>',
                       '<form><select name="ids"><option>Implicit</option>'):
            with self.subTest(source=source), self.assertRaises(RuntimeError):
                self.parse(source)

    def test_disabled_list_selection_is_observed_without_submitting_it(self):
        parser = RenderedForm()
        parser.feed('<form><input type="checkbox" name="chk_1" disabled>'
                    '<input type="checkbox" name="chk_2"></form>')
        self.assertEqual([('chk_1', True), ('chk_2', False)], parser.checkboxes)
        self.assertEqual([{}], parser.forms)

    def test_every_behavior_marker_is_required_by_the_actual_consumer(self):
        consumer = (Path(__file__).resolve().parents[1] / 'Symfony/merge_coverage.php').read_text()
        self.assertEqual(len(REQUIRED_CHECKS), len(set(REQUIRED_CHECKS)))
        for marker in REQUIRED_CHECKS:
            with self.subTest(marker=marker):
                self.assertIn(repr(marker) + ',', consumer)
        # Query the production consumer's source guard; its inventory is shared
        # with publishers rather than repeated as PHP assignment statements.
        result = subprocess.run(
            [os.environ.get('PHP', 'php'), str(Path(__file__).resolve().parents[1] / 'Fixtures/http-coverage-source-guard.php'), 'paths'],
            capture_output=True, text=True, timeout=30,
        )
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('tests/Symfony/cdef_legacy_page_scenarios.py', json.loads(result.stdout))
        self.assertIn('$requiredPaths = array_merge($requiredPaths, $legacyCallerPaths);', consumer)

    def test_navigation_links_decode_html_entities_without_changing_query_bytes(self):
        parser = RenderedForm()
        parser.feed('<a href="host.php?action=edit&amp;id=7">Device</a>'
                    '<form><input name="id" value="7">'
                    '<a href="data_sources.php?action=ds_edit&amp;id=3&amp;filter=a%26b">Source</a></form>')
        self.assertEqual(['host.php?action=edit&id=7',
                          'data_sources.php?action=ds_edit&id=3&filter=a%26b'], parser.links)
        self.assertEqual([{'id': '7'}], parser.forms)


class PageHeadTest(unittest.TestCase):
    HEAD = "<header id='cactiPageHead' class='cactiPageHead'><div id='tabs'></div></header>"
    MENU = ("<div id='navigation'><table role='presentation'><tr><td><table width='100%'></table></td></tr>"
            "<tr><td><a class='cactiLogo pic' href='/about.php' aria-label='About Kadupul'></a></td></tr></table></div>")

    def test_console_head_and_menu_contract(self):
        self.assertTrue(verify_page_head(self.HEAD + self.MENU, True))
        self.assertTrue(verify_page_head(self.HEAD + self.MENU))
        self.assertTrue(verify_page_head(self.HEAD, False))

    def test_previous_banner_division_and_redundant_roles_fail(self):
        for head in ("<div id='cactiPageHead' class='cactiPageHead' role='banner'></div>",
                     "<header id='cactiPageHead' role='banner'></header>",
                     self.HEAD + self.HEAD, ''):
            with self.subTest(head=head):
                self.assertFalse(verify_page_head(head))
                self.assertFalse(verify_page_head(head + self.MENU, True))

    def test_console_menu_requires_presentation_and_named_logo(self):
        for menu in (self.MENU.replace(" role='presentation'", ''),
                     self.MENU.replace(" aria-label='About Kadupul'", ''),
                     self.MENU.replace("aria-label='About Kadupul'", "aria-label=' '"),
                     self.MENU.replace('cactiLogo pic', 'pic'), ''):
            with self.subTest(menu=menu):
                self.assertFalse(verify_page_head(self.HEAD + menu, True))
        self.assertFalse(verify_page_head(self.HEAD + self.MENU, False))


if __name__ == '__main__':
    unittest.main()
