<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Prepended to a report worker only while the parent PHPUnit run collects
// coverage: measures the worker copies and the runtime they call.
use Kadupul\Tests\ReportWorkerCoverageRegistration;

$reportCoverageRoot = dirname(__DIR__, 2);
require_once $reportCoverageRoot . '/tests/Symfony/ReportWorkerCoverageRegistration.php';
$reportCoverageFixture = getenv('KADUPUL_REPORT_COVERAGE_FIXTURE');
if (!is_string($reportCoverageFixture) || !is_dir($reportCoverageFixture)) {
    throw new RuntimeException('Missing report worker fixture.');
}
define('REPORT_WORKER_TEST_COVERAGE', $reportCoverageRoot . '/' . ReportWorkerCoverageRegistration::RUNTIME);
define('RRD_TEST_COVERAGE_DIRECTORY', $reportCoverageFixture . '/coverage');
$reportCoverageCopies = [];
foreach (ReportWorkerCoverageRegistration::WORKERS as $reportCoverageWorker) {
    $reportCoverageCopies[$reportCoverageFixture . '/' . $reportCoverageWorker] = $reportCoverageRoot . '/' . $reportCoverageWorker;
}
define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', $reportCoverageCopies);
require $reportCoverageRoot . '/tests/Fixtures/rrd-process-coverage.php';
require_once $reportCoverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
$GLOBALS['nativeChildCoverageSnapshot'] = NativeChildCoverageEvidence::snapshot(
    $reportCoverageRoot,
    ReportWorkerCoverageRegistration::PRODUCER,
    (string) getenv('KADUPUL_REPORT_COVERAGE_SCENARIO'),
    ReportWorkerCoverageRegistration::SOURCES
);
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = ReportWorkerCoverageRegistration::MARKERS;
});
unset($reportCoverageRoot, $reportCoverageFixture, $reportCoverageCopies, $reportCoverageWorker);
