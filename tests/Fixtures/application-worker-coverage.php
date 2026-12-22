<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Prepended to a worker that ApplicationWorker starts, only while the parent
// PHPUnit run collects coverage. A copied source is measured under the name of
// the original, which rrd-process-coverage.php requires to be byte-identical.
use Kadupul\Tests\ApplicationWorker;

(static function (): void {
    $root = dirname(__DIR__, 2);
    require_once $root . '/include/vendor/autoload.php';
    require_once $root . '/tests/Symfony/ApplicationWorker.php';
    $application = getenv('KADUPUL_WORKER_COVERAGE_APPLICATION');
    $reports = getenv('KADUPUL_WORKER_COVERAGE_REPORTS');
    $worker = getenv('KADUPUL_WORKER_COVERAGE_WORKER');
    if (!is_string($application) || !is_string($reports) || !is_dir($reports) || !is_string($worker)) {
        throw new RuntimeException('Missing application worker coverage setup.');
    }
    $reduced = json_decode((string) getenv('KADUPUL_WORKER_COVERAGE_REDUCED'), true, 2, JSON_THROW_ON_ERROR);
    if (!is_array($reduced) || in_array($worker, $reduced, true)) {
        throw new RuntimeException('A worker is measured as a whole.');
    }
    $copies = $originals = [];
    // A worker refuses a web request before it loads a library.
    foreach (array_unique([$worker, ...(PHP_SAPI === 'cli' ? array_diff(ApplicationWorker::LIBRARIES, $reduced) : [])]) as $source) {
        // A copy that has only the workers it needs links to the other folders, or lacks the file.
        $used = realpath($application . '/' . $source);
        if ($used === realpath($root . '/' . $source)) {
            $originals[] = $root . '/' . $source;
        } elseif ($used !== false) {
            $copies[$used] = $root . '/' . $source;
        }
    }
    define('APPLICATION_WORKER_TEST_COVERAGE', $originals);
    define('RRD_TEST_COVERAGE_DIRECTORY', $reports);
    define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', $copies);
})();
require __DIR__ . '/rrd-process-coverage.php';
$GLOBALS['nativeChildCoverageSnapshot'] = NativeChildCoverageEvidence::snapshot(
    dirname(__DIR__, 2),
    ApplicationWorker::PRODUCER,
    (string) getenv('KADUPUL_WORKER_COVERAGE_SCENARIO'),
    ApplicationWorker::sources((string) getenv('KADUPUL_WORKER_COVERAGE_WORKER'))
);
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = ApplicationWorker::MARKERS;
});
