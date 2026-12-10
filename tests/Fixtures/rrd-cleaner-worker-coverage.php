<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Prepended to a worker RrdCleanerWorkerCoverageRegistration names only while
// the parent PHPUnit run collects coverage: measures the worker copy that was started.
use Kadupul\Tests\RrdCleanerWorkerCoverageRegistration;

$rrdWorkerCoverageRoot = dirname(__DIR__, 2);
require_once $rrdWorkerCoverageRoot . '/tests/Symfony/RrdCleanerWorkerCoverageRegistration.php';
$rrdWorkerCoverageFixture = getenv('KADUPUL_RRD_WORKER_COVERAGE_FIXTURE');
$rrdWorkerCoverageWorker = getenv('KADUPUL_RRD_WORKER_COVERAGE_WORKER');
if (!is_string($rrdWorkerCoverageFixture) || !is_dir($rrdWorkerCoverageFixture)
    || !in_array($rrdWorkerCoverageWorker, RrdCleanerWorkerCoverageRegistration::WORKERS, true)) {
    throw new RuntimeException('Missing RRD worker coverage fixture.');
}
define('RRD_CLEANER_WORKER_TEST_COVERAGE', true);
define('RRD_TEST_COVERAGE_DIRECTORY', $rrdWorkerCoverageFixture . '/coverage');
define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', [
    $rrdWorkerCoverageFixture . '/' . $rrdWorkerCoverageWorker => $rrdWorkerCoverageRoot . '/' . $rrdWorkerCoverageWorker,
]);
require $rrdWorkerCoverageRoot . '/tests/Fixtures/rrd-process-coverage.php';
require_once $rrdWorkerCoverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
$GLOBALS['nativeChildCoverageSnapshot'] = NativeChildCoverageEvidence::snapshot(
    $rrdWorkerCoverageRoot,
    RrdCleanerWorkerCoverageRegistration::PRODUCER,
    (string) getenv('KADUPUL_RRD_WORKER_COVERAGE_SCENARIO'),
    RrdCleanerWorkerCoverageRegistration::SOURCES
);
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = RrdCleanerWorkerCoverageRegistration::MARKERS;
});
unset($rrdWorkerCoverageRoot, $rrdWorkerCoverageFixture, $rrdWorkerCoverageWorker);
