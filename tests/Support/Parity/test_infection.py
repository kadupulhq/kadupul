"""Run the installed mutation adapter against controlled Pest outcomes."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from pathlib import Path
import subprocess
import tempfile
import unittest

from check import ROOT

ADAPTER = r"""
require 'include/vendor/autoload.php';
$adapter = (new ReflectionClass(Infection\TestFramework\PhpUnit\Adapter\PhpUnitAdapter::class))
    ->newInstanceWithoutConstructor();
exit($adapter->testsPass(stream_get_contents(STDIN)) ? 0 : 1);
"""


class MutationRunnerTest(unittest.TestCase):
    def test_infection_classification(self):
        cases = {
            "success": ("expect(2)->toBe(2);", 0),
            "failure": ("expect(1)->toBe(2);", 1),
            "exception": ("throw new RuntimeException('fixture');", 101),
            "skipped": ("$this->markTestSkipped('fixture');", 101),
            "isolated exception": (r"\Kadupul\Tests\isolated(fn() => throw new RuntimeException('child'));", 101),
            "isolated failure": (r"\Kadupul\Tests\isolated(fn() => expect(1)->toBe(2));", 1),
            "child warning": ("fwrite(STDERR, 'PHP Warning: unexpected diagnostic'.PHP_EOL); expect(1)->toBe(1);", 101),
            "incidental marker": ("echo 'Test has no errors!'.PHP_EOL; expect(1)->toBe(1);", 0),
            "isolated warning": (r"\Kadupul\Tests\isolated(function () { fwrite(STDERR, 'PHP Warning: injected'.PHP_EOL); expect(1)->toBe(1); });", 101),
            "empty": ("", 101),
        }
        with tempfile.TemporaryDirectory(dir=ROOT / "tests") as folder:
            path = Path(folder) / "ControlTest.php"
            for name, (body, expected) in cases.items():
                with self.subTest(outcome=name):
                    case = "test('control', function () { " + body + " });" if body else ""
                    path.write_text("<?php\n" + case + "\n")
                    result = subprocess.run(
                        ["php", "tests/bin/infection-pest.php", "--test-directory=.",
                         "-c", "phpunit-symfony.xml", str(path)],
                        cwd=ROOT, capture_output=True, timeout=60)
                    self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
                    adapter = subprocess.run(["php", "-r", ADAPTER], input=result.stdout, cwd=ROOT)
                    self.assertEqual(adapter.returncode, int(expected != 0))
