"""Protect original cases when a template adds a dataset."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from pathlib import Path
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from migration_discovery import original_variants


class OriginalVariantsTest(unittest.TestCase):
    def test_extra_templates_preserve_original_order(self):
        rows = [("render", f'dataset "{name}"') for name in ("c", "b", "a")]
        self.assertEqual(original_variants(["a", "c"], rows), [rows[2], rows[0]])

    def test_rejects_missing_or_duplicate_names(self):
        row = ("render", 'dataset "old"')
        for rows in ([], [row, row]):
            with self.assertRaises(ValueError):
                original_variants(["old"], rows)

    def test_numeric_provider_stays_positional(self):
        rows = [("method", "second"), ("method", "first")]
        self.assertEqual(original_variants(["0", "1"], rows), rows)
