<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Prepended to the settings worker only while the parent PHPUnit run collects
// coverage: measures the worker copy, its body and the settings rules it runs.
use Kadupul\Tests\SettingsWorkerCoverageRegistration;

$settingsCoverageRoot = dirname(__DIR__, 2);
require_once $settingsCoverageRoot . '/tests/Symfony/SettingsWorkerCoverageRegistration.php';
$settingsCoverageFixture = getenv('KADUPUL_SETTINGS_COVERAGE_FIXTURE');
if (!is_string($settingsCoverageFixture) || !is_dir($settingsCoverageFixture)) {
    throw new RuntimeException('Missing settings worker fixture.');
}
define('SETTINGS_WORKER_TEST_COVERAGE', array_map(
    static fn(string $file): string => $settingsCoverageRoot . '/' . $file,
    SettingsWorkerCoverageRegistration::RUNTIME
));
define('RRD_TEST_COVERAGE_DIRECTORY', $settingsCoverageFixture . '/coverage');
$settingsCoverageCopies = [];
foreach (SettingsWorkerCoverageRegistration::WORKERS as $settingsCoverageWorker) {
    $settingsCoverageCopies[$settingsCoverageFixture . '/' . $settingsCoverageWorker] = $settingsCoverageRoot . '/' . $settingsCoverageWorker;
}
define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', $settingsCoverageCopies);
require $settingsCoverageRoot . '/tests/Fixtures/rrd-process-coverage.php';
require_once $settingsCoverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
$GLOBALS['nativeChildCoverageSnapshot'] = NativeChildCoverageEvidence::snapshot(
    $settingsCoverageRoot,
    SettingsWorkerCoverageRegistration::PRODUCER,
    (string) getenv('KADUPUL_SETTINGS_COVERAGE_SCENARIO'),
    SettingsWorkerCoverageRegistration::SOURCES
);
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = SettingsWorkerCoverageRegistration::MARKERS;
});
unset($settingsCoverageRoot, $settingsCoverageFixture, $settingsCoverageCopies, $settingsCoverageWorker);
