#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Exercise exact native catalog admission and reviewed compatibility boundaries."""

import importlib.util
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import subprocess
import tempfile
import unittest

from verify_gettext_catalogs import compatibility, entries, RETIRED_MESSAGES, verify

ROOT = Path(__file__).resolve().parents[2]


class GettextCatalogIntegrityTest(unittest.TestCase):
    def setUp(self):
        self.owned = tempfile.TemporaryDirectory(prefix="kadupul-gettext-regression-")
        self.addCleanup(self.owned.cleanup)
        self.directory = Path(self.owned.name)
        self.catalogs = self.directory / "locales"
        shutil.copytree(ROOT / "locales/po", self.catalogs / "po")
        shutil.copytree(ROOT / "locales/LC_MESSAGES", self.catalogs / "LC_MESSAGES")

    def mutate(self, path, key, replacement):
        blocks = re.split(r"\n\s*\n", path.read_text())
        matched = 0
        for index, block in enumerate(blocks):
            if key in entries(block):
                matched += 1
                blocks[index] = replacement(block)
        self.assertEqual(1, matched, "Mutation must reach the actual selected catalog identity")
        path.write_text("\n\n".join(blocks))

    def test_generated_catalogs_are_admitted(self):
        verify(ROOT, self.catalogs)

    def test_missing_static_identity_is_rejected(self):
        self.mutate(self.catalogs / "po/cacti.pot", ("", "Delete", ""), lambda block: "")
        with self.assertRaisesRegex(ValueError, "POT differs"):
            verify(ROOT, self.catalogs)

    def test_each_legacy_legend_omission_is_rejected(self):
        pot = self.catalogs / "po/cacti.pot"
        original = pot.read_text()
        for label in ("Cur:", "Avg:", "Min:", "Max:"):
            with self.subTest(label=label):
                pot.write_text(original)
                self.mutate(pot, ("", label, ""), lambda block: "")
                with self.assertRaisesRegex(ValueError, "POT differs"):
                    verify(ROOT, self.catalogs)

    def test_nonlegend_compatibility_omission_is_rejected(self):
        key = next(key for key in compatibility(ROOT / "locales/historical-compatibility.json") if key[1] not in ("Cur:", "Avg:", "Min:", "Max:"))
        self.mutate(self.catalogs / "po/cacti.pot", key, lambda block: "")
        with self.assertRaisesRegex(ValueError, "POT differs"):
            verify(ROOT, self.catalogs)

    def test_undeclared_extra_identity_is_rejected(self):
        pot = self.catalogs / "po/cacti.pot"
        pot.write_text(pot.read_text() + '\n\nmsgid "Undeclared compatibility regression identity"\nmsgstr ""\n')
        with self.assertRaisesRegex(ValueError, "POT differs"):
            verify(ROOT, self.catalogs)

    def test_every_retired_ldap_identity_is_rejected(self):
        pot = self.catalogs / "po/cacti.pot"
        original = pot.read_text()
        for message in RETIRED_MESSAGES:
            with self.subTest(message=message):
                pot.write_text(original + "\n\nmsgid " + json.dumps(message) + '\nmsgstr ""\n')
                with self.assertRaisesRegex(ValueError, "Retired LDAP"):
                    verify(ROOT, self.catalogs)

    def test_changed_compatibility_identity_is_rejected(self):
        data = json.loads((ROOT / "locales/historical-compatibility.json").read_text())
        data["identities"][0]["identity"][1] += " altered"
        path = self.directory / "changed-manifest.json"
        path.write_text(json.dumps(data))
        with self.assertRaisesRegex(ValueError, "differ from review"):
            compatibility(path)

    def test_changed_compatibility_provenance_is_rejected(self):
        data = json.loads((ROOT / "locales/historical-compatibility.json").read_text())
        data["source_pot_sha256"] = "0" * 64
        path = self.directory / "changed-manifest.json"
        path.write_text(json.dumps(data))
        with self.assertRaisesRegex(ValueError, "provenance"):
            compatibility(path)

    def test_empty_reviewed_translation_even_after_recompile_is_rejected(self):
        po = self.catalogs / "po/fr-FR.po"
        self.mutate(po, ("", "Cur:", ""), lambda block: block.replace('msgstr "Cur :"', 'msgstr ""'))
        self.assertEqual("", entries(po.read_text())[("", "Cur:", "")]["msgstr"])
        subprocess.run(["msgfmt", "--check-format", str(po), "-o", str(self.catalogs / "LC_MESSAGES/fr-FR.mo")], check=True, timeout=30)
        with self.assertRaisesRegex(ValueError, "historical translation differs"):
            verify(ROOT, self.catalogs)

    def test_translation_defects_are_rejected(self):
        cases = (
            ("de-DE.po", ("", "Delete", ""), "Löschen", "Löschen!.", "ends with '!.'"),
            ("de-DE.po", ("", "Delete", ""), "Löschen", "Löschen?.", "ends with '\\?.'"),
            ("de-DE.po", ("", "Width (--width)", ""), "Breite (--width)", "Breite (--Breite)", "drops the RRDtool option --width"),
            ("fr-FR.po", ("", "Uptime:", ""), "\u00a0:", "& #160;:", "splits an HTML entity"),
        )
        for name, key, old, new, reason in cases:
            with self.subTest(name=name, new=new):
                po = self.catalogs / "po" / name
                original = po.read_text()
                self.mutate(po, key, lambda block: block.replace(old, new))
                with self.assertRaisesRegex(ValueError, reason):
                    verify(ROOT, self.catalogs)
                po.write_text(original)

    def test_mismatched_compiled_catalog_is_rejected(self):
        path = self.catalogs / "LC_MESSAGES/fr-FR.mo"
        path.write_bytes(path.read_bytes() + b"changed")
        with self.assertRaisesRegex(ValueError, "MO differs"):
            verify(ROOT, self.catalogs)

    def test_reviewed_translation_cannot_be_hidden_by_fuzzy_flag(self):
        po = self.catalogs / "po/fr-FR.po"
        self.mutate(po, ("", "Cur:", ""), lambda block: "#, fuzzy\n" + block)
        subprocess.run(["msgfmt", "--check-format", str(po), "-o", str(self.catalogs / "LC_MESSAGES/fr-FR.mo")], check=True, timeout=30)
        with self.assertRaisesRegex(ValueError, "translation flags differ"):
            verify(ROOT, self.catalogs)

    def test_missing_supported_pair_is_rejected(self):
        (self.catalogs / "po/fr-FR.po").unlink()
        (self.catalogs / "LC_MESSAGES/fr-FR.mo").unlink()
        with self.assertRaisesRegex(ValueError, "declared shipped locales"):
            verify(ROOT, self.catalogs)

    def test_static_location_drift_is_rejected(self):
        self.mutate(self.catalogs / "po/cacti.pot", ("", "Delete", ""), lambda block: re.sub(r"^#:.*$", "#: missing.php", block, flags=re.MULTILINE))
        with self.assertRaisesRegex(ValueError, "source locations"):
            verify(ROOT, self.catalogs)

    def test_stale_translation_file_reference_is_rejected(self):
        self.mutate(self.catalogs / "po/fr-FR.po", ("", "Delete", ""), lambda block: re.sub(r"^#: ", "#: missing.php ", block, count=1, flags=re.MULTILINE))
        with self.assertRaisesRegex(ValueError, "PO source locations"):
            verify(ROOT, self.catalogs)

    def test_recorded_build_time_is_rejected(self):
        for name in ("cacti.pot", "fr-FR.po"):
            with self.subTest(catalog=name):
                path = self.catalogs / "po" / name
                original = path.read_text()
                self.assertNotIn("POT-Creation-Date", original)
                stamped = original.replace('"Report-Msgid-Bugs-To:', '"POT-Creation-Date: 2026-12-09 21:55-0800\\n"\n"Report-Msgid-Bugs-To:', 1)
                self.assertNotEqual(original, stamped)
                path.write_text(stamped)
                with self.assertRaisesRegex(ValueError, "records a build time"):
                    verify(ROOT, self.catalogs)
                path.write_text(original)

    def test_line_numbered_reference_is_rejected(self):
        for name in ("cacti.pot", "fr-FR.po"):
            with self.subTest(catalog=name):
                path = self.catalogs / "po" / name
                original = path.read_text()
                self.mutate(path, ("", "Delete", ""), lambda block: re.sub(r"^#: (\S+)", r"#: \1:1", block, count=1, flags=re.MULTILINE))
                with self.assertRaisesRegex(ValueError, "records a source line"):
                    verify(ROOT, self.catalogs)
                path.write_text(original)

    def test_pure_line_move_is_admitted(self):
        # Moving a message within its file must not require new catalogs.
        source = self.directory / "moved-source"
        files = [path.relative_to(ROOT) for path in (*ROOT.glob("*.php"), *ROOT.glob("*/*.php"), *(ROOT / "src").rglob("*.php"))]
        for relative in files:
            (source / relative).parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(ROOT / relative, source / relative)
        shutil.copytree(ROOT / "templates", source / "templates")
        (source / "locales").mkdir(exist_ok=True)
        for name in ("catalogs.json", "historical-compatibility.json"):
            shutil.copy2(ROOT / "locales" / name, source / "locales" / name)
        reference = entries((self.catalogs / "po/cacti.pot").read_text())[("", "Delete", "")]["references"].split()[0]
        moved = source / reference
        original = moved.read_text()
        first, rest = original.split("\n", 1)
        moved.write_text(first + "\n\n\n\n" + rest)
        verify(source, self.catalogs)

    def test_build_entry_reports_failed_compatibility_as_incomplete(self):
        build = self.directory / "owned-build"
        (build / "include").mkdir(parents=True)
        (build / "src").mkdir()
        (build / "tests/security").mkdir(parents=True)
        shutil.copytree(ROOT / "locales", build / "locales")
        shutil.copy2(ROOT / "tests/security/verify_gettext_catalogs.py", build / "tests/security/verify_gettext_catalogs.py")
        (build / "include/cacti_version").write_text("1.2.34")
        (build / "fixture.php").write_text("<?php __('Delete');\n")
        evidence = build / "locales/historical-compatibility.json"
        data = json.loads(evidence.read_text())
        data["source_commit"] = "0" * 40
        evidence.write_text(json.dumps(data))
        result = subprocess.run(["sh", "locales/build_gettext.sh"], cwd=build, capture_output=True, text=True, timeout=120)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("compatibility merge failed", result.stderr)
        self.assertIn("artifacts remain incomplete", result.stderr)
        self.assertIn("provenance differs", result.stderr)
        self.assertTrue((build / "locales/po/cacti.pot").is_file())
        self.assertTrue((build / "locales/LC_MESSAGES/fr-FR.mo").is_file())
        self.assertEqual({("", "Delete", "")}, set(entries((build / "locales/po/cacti.pot").read_text())))

    def test_missing_twig_extractor_refuses_before_po_or_mo_rewrites(self):
        build = self.directory / "missing-extractor-build"
        for directory in ("include", "src", "templates/platform"):
            (build / directory).mkdir(parents=True)
        shutil.copytree(self.catalogs, build / "locales")
        shutil.copy2(ROOT / "locales/build_gettext.sh", build / "locales/build_gettext.sh")
        (build / "include/cacti_version").write_text("1.3.0")
        (build / "fixture.php").write_text("<?php __('Delete');\n")
        (build / "templates/platform/console_home_body.html.twig").write_text("{% trans %}Console Page{% endtrans %}")
        po = build / "locales/po/fr-FR.po"
        mo = build / "locales/LC_MESSAGES/fr-FR.mo"
        original = (po.read_bytes(), mo.read_bytes())
        result = subprocess.run(["sh", "locales/build_gettext.sh"], cwd=build, capture_output=True, text=True, timeout=120)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Console Twig extraction failed", result.stderr)
        self.assertIn("artifacts remain incomplete", result.stderr)
        self.assertEqual(original, (po.read_bytes(), mo.read_bytes()))

    def catalog_build(self):
        build = self.directory / "glob-build"
        for directory in ("include", "src", "locales/po", "locales/LC_MESSAGES", "bin"):
            (build / directory).mkdir(parents=True)
        shutil.copy2(ROOT / "locales/build_gettext.sh", build / "locales/build_gettext.sh")
        (build / "include/cacti_version").write_text("1.3.0")
        (build / "fixture.php").write_text("<?php __('Delete');\n")
        # The historical merger requires the full shipped locale set; its
        # admission and failure paths are exercised separately above.
        mise = build / "bin/mise"
        mise.write_text("#!/bin/sh\nexit 0\n")
        mise.chmod(0o755)
        environment = os.environ | {"PATH": str(build / "bin") + os.pathsep + os.environ["PATH"]}
        return build, environment

    def test_pinned_build_checks_versions_before_changing_catalogs(self):
        build, environment = self.catalog_build()
        tool = build / "bin/xgettext"
        tool.write_text('#!/bin/sh\necho "xgettext (GNU gettext-tools) 0.21"\n')
        tool.chmod(0o755)
        pot = build / "locales/po/cacti.pot"
        pot.write_text("original")
        result = subprocess.run(["sh", "locales/build_gettext.sh", "--pinned"], cwd=build,
                                env=environment, capture_output=True, text=True, timeout=30)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("requires GNU gettext 1.0 for xgettext", result.stderr)
        self.assertEqual("original", pot.read_text())

    def test_pinned_build_passes_original_catalog_to_merger(self):
        build, environment = self.catalog_build()
        pot = build / "locales/po/cacti.pot"
        pot.write_text("original")
        for name in ("xgettext", "msgmerge", "msgattrib", "msgfmt", "msgcat"):
            tool = build / "bin" / name
            real = shlex.quote(shutil.which(name))
            tool.write_text(f'#!/bin/sh\nif [ "$1" = --version ]; then echo "{name} (GNU gettext-tools) 1.0"; '
                            f'else exec {real} "$@"; fi\n')
            tool.chmod(0o755)
        (build / "bin/mise").write_text('#!/bin/sh\nset -eu\ncp "$6/cacti.pot" saved.pot\n')
        result = subprocess.run(["sh", "locales/build_gettext.sh", "--pinned"], cwd=build,
                                env=environment, capture_output=True, text=True, timeout=30)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("original", (build / "saved.pot").read_text())
        self.assertEqual({("", "Delete", "")}, set(entries(pot.read_text())))

    def test_pinned_order_keeps_only_current_messages_and_translations(self):
        spec = importlib.util.spec_from_file_location("historical", ROOT / "locales/merge_historical_compatibility.py")
        historical = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(historical)
        header = 'msgid ""\nmsgstr ""'
        first = 'msgid "Save"\nmsgstr "Enregistrer"'
        second = 'msgid "Delete"\nmsgstr "Supprimer"'
        removed = 'msgid "Exit"\nmsgstr "Quitter"'
        changed = 'msgid "Print"\nmsgstr "Imprimer"'
        added = 'msgctxt "File"\nmsgid "Save"\nmsgstr "Enregistrer"'
        previous = "\n\n".join([header, first, removed, second, changed.replace("Imprimer", "")])
        current = "\n\n".join([header, second, changed, added, first]) + "\n"
        ordered = historical.preserve_order(previous, current)
        self.assertEqual("\n\n".join([header, first, second, changed, added]) + "\n", ordered)
        self.assertEqual(entries(current), entries(ordered))
        self.assertEqual(ordered, historical.preserve_order(ordered, current))

    def test_build_without_po_files_has_no_listing_errors(self):
        build, environment = self.catalog_build()
        result = subprocess.run(["sh", "locales/build_gettext.sh"], cwd=build, env=environment, capture_output=True, text=True, timeout=30)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("", result.stderr)
        self.assertTrue((build / "locales/po/cacti.pot").is_file())
        self.assertEqual([], list((build / "locales/LC_MESSAGES").iterdir()))

    def test_build_keeps_catalog_names_with_whitespace_intact(self):
        build, environment = self.catalog_build()
        names = ("fr-FR", "test locale", "line\nbreak")
        for name in names:
            (build / f"locales/po/{name}.po").write_text('msgid ""\nmsgstr ""\n"Content-Type: text/plain; charset=UTF-8\\n"\n\nmsgid "Delete"\nmsgstr "Supprimer"\n')
        result = subprocess.run(["sh", "locales/build_gettext.sh"], cwd=build, env=environment, capture_output=True, text=True, timeout=30)
        self.assertEqual(0, result.returncode, result.stderr)
        for name in names:
            self.assertTrue((build / f"locales/LC_MESSAGES/{name}.mo").is_file(), name)
            self.assertEqual("Supprimer", entries((build / f"locales/po/{name}.po").read_text())[("", "Delete", "")]["msgstr"])


if __name__ == "__main__":
    unittest.main()
