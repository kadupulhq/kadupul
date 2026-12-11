<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Prepended to a Plugin Management worker only while the parent PHPUnit run
// collects coverage: measures the worker copies and the runtime they call.
use Kadupul\Tests\Extensions\PluginManagementCoverageRegistration;

$pluginCoverageRoot = dirname(__DIR__, 2);
require_once $pluginCoverageRoot . '/tests/Symfony/Extensions/PluginManagementCoverageRegistration.php';
$pluginCoverageFixture = getenv('KADUPUL_PLUGIN_COVERAGE_FIXTURE');
if (!is_string($pluginCoverageFixture) || !is_dir($pluginCoverageFixture)) {
    throw new RuntimeException('Missing plugin management worker fixture.');
}
define('PLUGIN_MANAGEMENT_TEST_COVERAGE', $pluginCoverageRoot . '/' . PluginManagementCoverageRegistration::RUNTIME);
define('RRD_TEST_COVERAGE_DIRECTORY', $pluginCoverageFixture . '/coverage');
$pluginCoverageCopies = [];
foreach (PluginManagementCoverageRegistration::WORKERS as $pluginCoverageWorker) {
    $pluginCoverageCopies[$pluginCoverageFixture . '/' . $pluginCoverageWorker] = $pluginCoverageRoot . '/' . $pluginCoverageWorker;
}
define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', $pluginCoverageCopies);
require $pluginCoverageRoot . '/tests/Fixtures/rrd-process-coverage.php';
require_once $pluginCoverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
$GLOBALS['nativeChildCoverageSnapshot'] = NativeChildCoverageEvidence::snapshot(
    $pluginCoverageRoot,
    PluginManagementCoverageRegistration::PRODUCER,
    (string) getenv('KADUPUL_PLUGIN_COVERAGE_SCENARIO'),
    PluginManagementCoverageRegistration::SOURCES
);
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = PluginManagementCoverageRegistration::MARKERS;
});
unset($pluginCoverageRoot, $pluginCoverageFixture, $pluginCoverageCopies, $pluginCoverageWorker);
