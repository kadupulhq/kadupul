"""Negative controls for the migration oracle."""

# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
import copy
import json
import unittest

from check import HERE, inventory, unique, verify


class OracleTest(unittest.TestCase):
    def setUp(self):
        self.expected = {"code": 403, "error": "AccessDenied", "work": []}
        record = {"before": {"jobs": []}, "after": {"jobs": []}, "value": self.expected}
        self.pair = {side: copy.deepcopy(record) for side in ("legacy", "modern")}

    def test_matching_exception_contract(self):
        verify(self.expected, self.pair)

    def test_two_equal_wrong_results(self):
        for observation in self.pair.values():
            observation["value"]["code"] = 200
        with self.assertRaisesRegex(ValueError, "oracle"):
            verify(self.expected, self.pair)

    def test_result_changes(self):
        for patch in [{"code": 200}, {"code": 403.0}, {"code": "403"}, {"error": None}, {"work": ["run"]}]:
            with self.subTest(patch=patch), self.assertRaisesRegex(ValueError, "oracle"):
                pair = copy.deepcopy(self.pair)
                pair["modern"]["value"].update(patch)
                verify(self.expected, pair)

    def test_missing_key(self):
        del self.pair["legacy"]["value"]["error"]
        with self.assertRaisesRegex(ValueError, "oracle"):
            verify(self.expected, self.pair)

    def test_order(self):
        self.pair["modern"]["value"] = dict(reversed(self.expected.items()))
        with self.assertRaisesRegex(ValueError, "oracle"):
            verify(self.expected, self.pair)

    def test_swallowed_exception(self):
        self.pair["modern"]["value"]["error"] = None
        with self.assertRaisesRegex(ValueError, "oracle"):
            verify(self.expected, self.pair)

    def test_only_controller_metadata_is_unordered(self):
        from functions import harness
        actual = {"signature": [], "result": {"pairs": [["b", 2], ["a", 1]]}}
        other = dict(reversed(actual.items()))
        self.assertEqual(harness.canonical(actual), harness.canonical(other))
        reversed_pairs = {"signature": [], "result": {"pairs": [["a", 1], ["b", 2]]}}
        self.assertNotEqual(harness.canonical(actual), harness.canonical(reversed_pairs))

    def test_heartbeat_gap_cannot_hide_a_wrong_command(self):
        from check import verify_updates
        rows = [[1000002000, "1"], [1000000800, None]]
        commands = [["update", "sample.rrd", "--template", "speed", "1000000800:U", "1000002000:1"]]
        verify_updates(rows, commands, "modern")
        commands[0][-1] = "1000002000:999"
        with self.assertRaisesRegex(ValueError, "update"):
            verify_updates(rows, commands, "modern")

    def test_no_writes_on_denial(self):
        self.pair["modern"]["after"]["jobs"].append(1)
        with self.assertRaisesRegex(ValueError, "read-only"):
            verify(self.expected, self.pair)

    def test_initial_state(self):
        for phase in ("before", "after"):
            self.pair["legacy"][phase]["jobs"].append(1)
        with self.assertRaisesRegex(ValueError, "initial states"):
            verify(self.expected, self.pair)

    def test_missing_implementation(self):
        del self.pair["modern"]
        with self.assertRaises(ValueError):
            verify(self.expected, self.pair)

    def test_duplicate_key(self):
        with self.assertRaisesRegex(ValueError, "duplicate"):
            json.loads('{"id":1,"id":1}', object_pairs_hook=unique)

    def test_reduced_or_duplicate_scope(self):
        contracts = json.loads((HERE / "contracts.json").read_text(), object_pairs_hook=unique)
        self.assertEqual(len(inventory(contracts)), 75)
        cases = contracts["rrd.update"]["scenarios"]
        cases.append(cases[0])
        with self.assertRaisesRegex(ValueError, "duplicate"):
            inventory(contracts)
        cases.pop()
        cases.pop()
        with self.assertRaisesRegex(ValueError, "scope"):
            inventory(contracts)


class MetricTest(unittest.TestCase):
    def test_lost_line_cannot_be_offset_by_a_new_hit(self):
        from clover import compare
        before = {"src/X.php": {1: True, 2: False}}
        after = {"src/X.php": {1: False, 2: True}}
        self.assertEqual(compare(before, after)["files"]["src/X.php"]["lost"], [1])
        for broken in ({}, {"src/X.php": {1: True}}):
            with self.assertRaises(ValueError):
                compare(before, broken)

    def test_coverage(self):
        from metrics import coverage
        good = {"sha256": "v1", "driver": "xdebug", "lines": [95, 100], "branches": [9, 10]}
        expected = {"src/X/Domain/S.php": "v1"}
        coverage(expected, dict.fromkeys(expected, good))
        for patch in [{"sha256": "v0"}, {"driver": "pcov"}, {"lines": [94999, 100000]},
                      {"branches": [89999, 100000]}, {"lines": [0, 0]}, {"branches": [10, 9]}]:
            with self.subTest(patch=patch), self.assertRaises(ValueError):
                coverage(expected, dict.fromkeys(expected, good | patch))
        with self.assertRaises(ValueError):
            coverage(expected, {})

    def test_branch_instrumentation_preserves_the_complete_suite_and_all_domain_files(self):
        from metrics import ET, ROOT, service_configuration
        expected = {"src/A/Domain/One.php": "v1", "src/B/Domain/Two.php": "v2"}
        original = ET.parse(ROOT / "phpunit-symfony.xml")
        config = service_configuration(expected)
        self.assertEqual(config.getroot().attrib, original.getroot().attrib)
        self.assertEqual(ET.tostring(config.find("testsuites")), ET.tostring(original.find("testsuites")))
        self.assertEqual(ET.tostring(config.find("php")), ET.tostring(original.find("php")))
        self.assertEqual([(item.tag, item.text) for item in config.find("source/include")],
                         [("file", path) for path in sorted(expected)])
        # Ignored code would otherwise report nothing to measure and be not applicable.
        self.assertEqual(config.find("coverage").get("disableCodeCoverageIgnore"), "true")
        with self.assertRaisesRegex(ValueError, "missing domain coverage scope"):
            service_configuration({})

    def test_service_measurements_require_fresh_branch_totals(self):
        import hashlib
        import tempfile
        from pathlib import Path
        from metrics import ROOT, measurements, coverage
        with tempfile.TemporaryDirectory(dir=ROOT / "tests") as directory:
            folder = Path(directory)
            source = folder / "Example.php"
            source.write_text("<?php function f(bool $b): int {return $b ? 0 : 1;}")
            key = source.relative_to(ROOT).as_posix()
            expected = {key: hashlib.sha256(source.read_bytes()).hexdigest()}
            # File identifier emitted by php-code-coverage for the exact fixture above.
            digest = "9432d25dc8eb13a4ab4ceed4a8af5e87976d29bf"
            report = folder / "index.xml"
            xml = f"""<phpunit xmlns="https://schema.phpunit.de/coverage/1.0">
                <build branchCoverage="true"><driver name="Xdebug"/></build>
                <project source="{folder}"><tests><test status="success"/></tests>
                <file href="Example.php.xml" hash="{digest}"><totals>
                <lines executed="1" executable="1"/><branches tested="9" count="10"/>
                </totals></file></project></phpunit>"""
            report.write_text(xml)
            coverage(expected, measurements(report, expected))
            for bad in (xml.replace("Xdebug", "PCOV"), xml.replace("success", "skipped"),
                        xml.replace(digest, "0"*40), xml.replace('tested="9"', 'tested="8"'),
                        xml.replace("true", "false"), xml.replace("Example.php", "Other.php")):
                report.write_text(bad)
                with self.assertRaises(ValueError):
                    coverage(expected, measurements(report, expected))

    def test_file_with_nothing_to_measure_is_not_applicable(self):
        from metrics import coverage
        empty = {"sha256": "v1", "driver": "xdebug", "lines": [0, 0], "branches": [0, 0]}
        expected = {"src/X/Domain/E.php": "v1"}
        coverage(expected, dict.fromkeys(expected, empty))
        # Not applicable is per file: a later file below the threshold still fails.
        both = expected | {"src/X/Domain/S.php": "v2"}
        low = {"sha256": "v2", "driver": "xdebug", "lines": [0, 1], "branches": [0, 1]}
        with self.assertRaises(ValueError):
            coverage(both, {"src/X/Domain/E.php": empty, "src/X/Domain/S.php": low})

    def test_only_a_matching_record_of_integer_zeros_is_not_applicable(self):
        from metrics import coverage
        empty = {"sha256": "v1", "driver": "xdebug", "lines": [0, 0], "branches": [0, 0]}
        expected = {"src/X/Domain/E.php": "v1"}
        for patch in [{"sha256": "v0"}, {"driver": "pcov"},
                      {"lines": [0, 10]}, {"branches": [0, 4]}, {"lines": [10, 10]}, {"branches": [4, 4]},
                      {"lines": [1, 0]}, {"branches": [1, 0]}, {"lines": [0, -1]},
                      {"lines": [False, False]}, {"lines": [0.0, 0.0]}, {"branches": ["0", "0"]},
                      {"lines": [None, None]}, {"lines": []}, {"branches": [0]}, {"branches": [0, 0, 0]}]:
            with self.subTest(patch=patch), self.assertRaises((ValueError, TypeError)):
                coverage(expected, dict.fromkeys(expected, empty | patch))
        with self.assertRaises(ValueError):
            coverage(expected, {})

    def test_report_entries_without_data_never_pass(self):
        import hashlib
        import tempfile
        from pathlib import Path
        from metrics import ROOT, measurements, coverage
        with tempfile.TemporaryDirectory(dir=ROOT / "tests") as directory:
            folder = Path(directory)
            source = folder / "Example.php"
            source.write_text("<?php enum Example { case A; }")
            key = source.relative_to(ROOT).as_posix()
            expected = {key: hashlib.sha256(source.read_bytes()).hexdigest()}
            # File identifier emitted by php-code-coverage for the exact fixture above.
            digest = "1d7b12850d9b2f9e856a16795536b36aa339e029"
            report = folder / "index.xml"
            xml = f"""<phpunit xmlns="https://schema.phpunit.de/coverage/1.0">
                <build branchCoverage="true"><driver name="Xdebug"/></build>
                <project source="{folder}"><tests><test status="success"/></tests>
                <file href="Example.php.xml" hash="{digest}"><totals>
                <lines executable="0" executed="0"/><branches count="0" tested="0"/>
                </totals></file></project></phpunit>"""
            report.write_text(xml)
            coverage(expected, measurements(report, expected))
            unmeasured = '<branches count="0" tested="0"/>'
            for bad in (xml.replace(unmeasured, ""),
                        xml.replace(unmeasured, "").replace('executable="0"', 'executable="3"'),
                        xml.replace('<lines executable="0" executed="0"/>', "")):
                report.write_text(bad)
                with self.assertRaisesRegex(ValueError, "Example.php"):
                    measurements(report, expected)
            for bad in (xml.replace("Example.php", "Other.php"), xml.replace(digest, "0" * 40),
                        xml.replace('executable="0"', 'executable="3"')):
                report.write_text(bad)
                with self.assertRaises(ValueError):
                    coverage(expected, measurements(report, expected))

    def test_skip_evidence_needs_complete_execution_and_exact_data_set(self):
        import tempfile
        from pathlib import Path
        from skips import observations
        with tempfile.TemporaryDirectory() as directory:
            events = Path(directory) / "events"
            report = Path(directory) / "junit.xml"
            report.write_text("""<testsuites><testsuite tests="1" skipped="1">
                <testcase class="Example" name='sample with data set "first"'><skipped/></testcase>
                </testsuite></testsuites>""")
            skip = 'Test Skipped (P\\Example::__pest_evaluable_sample#first)\nMissing extension\n'
            end = 'PHPUnit Finished (Shell Exit Code: 0)\n'
            events.write_text(skip + end)
            self.assertEqual(len(observations(events, report, 1)), 1)
            with self.assertRaises(ValueError):
                observations(events, report, 2)
            for broken in (end, skip, skip.replace("first", "second") + end, skip + skip + end):
                events.write_text(broken)
                with self.assertRaises(ValueError):
                    observations(events, report, 1)

    def test_only_a_fresh_matching_pcov_pass_can_supply_a_driver_skip(self):
        import tempfile
        import time
        from pathlib import Path
        from unittest.mock import patch
        from skips import MINIMUM, checked_run

        with tempfile.TemporaryDirectory() as directory, patch.dict(MINIMUM, symfony=1):
            events, junit, pcov, report = [Path(directory) / name for name in ("events", "xml", "pcov", "report")]
            case = 'P\\Symfony\\WorkerIoCoverageTest::__pest_evaluable_sample#first'
            end = 'PHPUnit Finished (Shell Exit Code: 0)\n'
            skip = f'Test Skipped ({case})\nThe actual copied-worker collector requires PCOV.\n{end}'
            passed = f'Test Passed ({case})\n{end}'
            xml = """<testsuites><testsuite tests="1" skipped="1">
                <testcase class="Symfony\\WorkerIoCoverageTest" name='sample with data set "first"'><skipped/></testcase>
                </testsuite></testsuites>"""
            success = xml.replace('skipped="1"', 'skipped="0"').replace('<skipped/>', '')
            events.write_text(skip)
            junit.write_text(xml)
            pcov.write_text(passed)
            report.write_text(success)
            args = ('symfony', events, junit, 0, pcov, report)
            self.assertEqual(checked_run(*args), 0)
            with self.assertRaisesRegex(ValueError, "stale"):
                checked_run('symfony', events, junit, time.time() + 60, pcov, report)
            with self.assertRaisesRegex(ValueError, "both"):
                checked_run('symfony', events, junit, 0, pcov)
            for main, other, evidence in [
                    (skip.replace("PCOV", "another driver"), passed, success),
                    (skip.replace("PCOV.", "PCOV and an extra service."), passed, success),
                    (skip, skip, xml),
                    (skip, passed, success.replace("first", "second")),
                    (skip, passed.replace("first", "second"), success.replace("first", "second")),
                    (skip, passed.replace(end, ""), success)]:
                events.write_text(main)
                pcov.write_text(other)
                report.write_text(evidence)
                with self.assertRaises(ValueError):
                    checked_run(*args)

    def test_unreviewed_skip_is_rejected(self):
        from skips import prerequisites, verify
        known = prerequisites()
        for suite, rows in known.items():
            verify(suite, rows)
            with self.assertRaisesRegex(ValueError, "new or changed"):
                verify(suite, {next(iter(rows)): "no reason"})
            with self.assertRaisesRegex(ValueError, "new or changed"):
                verify(suite, {"unknown": next(iter(rows.values()))})

    def test_mutation(self):
        from metrics import mutation
        good = dict(totalMutantsCount=10, killedCount=8, escapedCount=1, notCoveredCount=1,
                    killedByStaticAnalysisCount=0, timeOutCount=0, syntaxErrorCount=0, errorCount=0, skippedCount=0, ignoredCount=0)
        mutation(good, 80)
        with self.assertRaises(ValueError):
            mutation(good, 90)
        for change in [dict(timeOutCount=1), dict(errorCount=1), dict(totalMutantsCount=11),
                       dict(escapedCount=2, killedCount=7)]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                mutation(good | change, 80)

    def test_checkpoint_rejects_missing_and_misrepresented_results(self):
        from scorecard import CHECKPOINT, read, validate
        data = read(CHECKPOINT)
        validate(data)
        for key in ("pairedLogs", "functionResults", "orderedResults", "metrics"):
            partial = copy.deepcopy(data)
            partial[key].popitem()
            with self.subTest(removed=key), self.assertRaises(ValueError):
                validate(partial)
        for key, hit, total in (("warnings", 1, 1), ("warnings", 0, None), ("functions.modern", 1, 1), ("mutation.overall", 0, None)):
            partial = copy.deepcopy(data)
            partial["metrics"][key].update(numerator=hit, denominator=total, status="passed")
            with self.assertRaises(ValueError):
                validate(partial)
        for change in ({"functionSummary": {}}, {"caseMapSha256": "0"*64}):
            with self.subTest(field=next(iter(change))), self.assertRaises(ValueError):
                validate(data | change)
        for field, result in (("pairedLogs", None), ("pairedLogs", {"sha256": "f"*64, "status": "blocked"}),
                              ("orderedResults", "unknown")):
            partial = copy.deepcopy(data)
            partial[field][next(iter(partial[field]))] = result
            with self.assertRaises(ValueError):
                validate(partial)
        for patch in ({"numerator": 5, "denominator": 100}, {"numerator": None}, {"denominator": 0}):
            partial = copy.deepcopy(data)
            partial["metrics"]["duplication"].update(patch)
            with self.assertRaises(ValueError):
                validate(partial)

    def test_clover_requires_a_full_fresh_line_inventory(self):
        from pathlib import Path
        import tempfile
        import time
        from clover import CHILD, parse
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder).resolve()
            source = root / CHILD
            source.parent.mkdir(parents=True)
            source.write_text("<?php echo 1;")
            evidence = root / "clover.xml"
            since = int(time.time())
            for offset, number in [(0, 1), (0, 999999), (-10, 1)]:
                evidence.write_text(
                    f'<coverage generated="{since + offset}"><project><file name="{source}">'
                    f'<line type="stmt" num="{number}" count="1"/></file></project></coverage>')
                with self.assertRaises(ValueError):
                    parse(evidence, root, since)

    def test_new_findings_cannot_cancel_fixed_findings(self):
        from metrics import additions
        self.assertEqual(additions(["A", "B"], ["B", "C"]), ["C"])
        with self.assertRaises(ValueError):
            additions(None, [])

    def test_empty_discovery(self):
        from pathlib import Path
        import sys
        import tempfile
        sys.path.insert(0, str(HERE.parents[1] / "tools"))
        try:
            from migration_discovery import discovery
            with tempfile.TemporaryDirectory() as tmp:
                path = Path(tmp) / "list.xml"
                with self.assertRaises(FileNotFoundError):
                    discovery(path)
                path.write_text("<testSuite><tests/></testSuite>")
                with self.assertRaisesRegex(ValueError, "empty"):
                    discovery(path)
        finally:
            sys.path.pop(0)

    def test_function_inventory_and_oracle(self):
        from functions import compare, harness
        cases = harness.load_function_cases(harness.FUNCTION_CASES)
        fixtures = {name: harness.restore_function_defaults(json.loads(
            (harness.function_golden_root("kadupul", "8.4") / (name + ".json")).read_text())) for name in cases}
        rows = compare(cases, fixtures, fixtures)
        self.assertEqual(len(rows), 1460)
        self.assertEqual(set(rows.values()), {"agreement"})
        broken = copy.deepcopy(fixtures)
        first = broken["array_rekey"]["cases"][0]
        key = f"function.array_rekey.{first['id']}@mariadb:10.11"
        first["result"] = None
        self.assertEqual(compare(cases, broken, broken)[key], "regression")
        self.assertEqual(compare(cases, broken, fixtures)[key], "unresolved")
        del broken["array_rekey"]
        self.assertEqual(compare(cases, broken, fixtures)[key], "blocked")
        del cases["array_rekey"]
        with self.assertRaisesRegex(ValueError, "inventory changed"):
            compare(cases, fixtures, fixtures)

    def test_golden_replay(self):
        from golden import REFERENCE, ROOT, read, replay, source_provenance
        scope = read(HERE / "goldens.json")
        source = source_provenance()
        revision = source["harness_revision"]
        image = next(line.split()[1] for line in (ROOT / "tests/behavior/Dockerfile").read_text().splitlines()
                     if line.startswith("FROM ") and ":8.4-apache@" in line)
        db = next(line.split()[1] for line in (ROOT / "tests/behavior/compose.yml").read_text().splitlines()
                  if line.strip().startswith("image:") and "mariadb" in line)
        data = dict(format=2, target="test", complete=True, error=None, revision=revision, schema_sha256="f"*64, php="8.4",
                    base_image=dict(ref=image, db_ref=db, packages="fixtures", runtime="PHP 8.4"),
                    application_images=dict.fromkeys(["web", "snmp", "db"], "sha256:" + "a"*64),
                    provenance=source, scenarios={key: read(REFERENCE / (key + ".json")) for key in scope})
        self.assertEqual(replay(data, revision, "f"*64, scope)["api/ajax-hosts"], "passed")
        data["scenarios"]["api/ajax-hosts"]["status"] = 403
        self.assertEqual(replay(data, revision, "f"*64, scope)["api/ajax-hosts"], "regression")
        for change in [{"complete": False}, {"inventory_missing": ["missing"]}, {"base_image": "INVALID"},
                       {"application_images": "INVALID"}, {"provenance": "INVALID"}, {"revision": "a"*40}]:
            with self.subTest(change=change), self.assertRaises((RuntimeError, ValueError)):
                replay(data | change, revision, "f"*64, scope)
        del data["scenarios"]["api/ajax-hosts"]
        with self.assertRaises(RuntimeError):
            replay(data, revision, "f"*64, scope)
