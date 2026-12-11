<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Prepended to a log, link or help worker only while the parent PHPUnit run
// collects coverage: measures the worker copies and the runtimes they call.
use Kadupul\Tests\LogLinkHelpWorkerCoverageRegistration;

$logLinkHelpCoverageRoot = dirname(__DIR__, 2);
require_once $logLinkHelpCoverageRoot . '/tests/Symfony/LogLinkHelpWorkerCoverageRegistration.php';
$logLinkHelpCoverageFixture = getenv('KADUPUL_LOG_LINK_HELP_COVERAGE_FIXTURE');
if (!is_string($logLinkHelpCoverageFixture) || !is_dir($logLinkHelpCoverageFixture)) {
    throw new RuntimeException('Missing log, link and help worker fixture.');
}
define('LOG_LINK_HELP_WORKER_TEST_COVERAGE', array_map(
    static fn(string $runtime): string => $logLinkHelpCoverageRoot . '/' . $runtime,
    LogLinkHelpWorkerCoverageRegistration::RUNTIMES
));
define('RRD_TEST_COVERAGE_DIRECTORY', $logLinkHelpCoverageFixture . '/coverage');
$logLinkHelpCoverageCopies = [];
foreach (LogLinkHelpWorkerCoverageRegistration::WORKERS as $logLinkHelpCoverageWorker) {
    $logLinkHelpCoverageCopies[$logLinkHelpCoverageFixture . '/' . $logLinkHelpCoverageWorker] = $logLinkHelpCoverageRoot . '/' . $logLinkHelpCoverageWorker;
}
define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', $logLinkHelpCoverageCopies);
require $logLinkHelpCoverageRoot . '/tests/Fixtures/rrd-process-coverage.php';
require_once $logLinkHelpCoverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
$GLOBALS['nativeChildCoverageSnapshot'] = NativeChildCoverageEvidence::snapshot(
    $logLinkHelpCoverageRoot,
    LogLinkHelpWorkerCoverageRegistration::PRODUCER,
    (string) getenv('KADUPUL_LOG_LINK_HELP_COVERAGE_SCENARIO'),
    LogLinkHelpWorkerCoverageRegistration::SOURCES
);
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = LogLinkHelpWorkerCoverageRegistration::MARKERS;
});
unset($logLinkHelpCoverageRoot, $logLinkHelpCoverageFixture, $logLinkHelpCoverageCopies, $logLinkHelpCoverageWorker);
