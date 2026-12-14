<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Prepended to each graph viewer page request only while the parent PHPUnit run
// collects coverage; GraphViewerCoverageRegistration admits what it records.
$graphViewerCoverageRoot = dirname(__DIR__, 2);
require_once $graphViewerCoverageRoot . '/tests/Symfony/GraphViewerCoverageRegistration.php';
$graphViewerCoverageSnapshot = Kadupul\Tests\GraphViewerCoverageRegistration::configureChild($graphViewerCoverageRoot);
require $graphViewerCoverageRoot . '/tests/Fixtures/rrd-process-coverage.php';
$GLOBALS['nativeChildCoverageSnapshot'] = $graphViewerCoverageSnapshot;
register_shutdown_function(static function (): void {
    $GLOBALS['nativeChildCoverageMarkers'] = Kadupul\Tests\GraphViewerCoverageRegistration::completed();
});
unset($graphViewerCoverageRoot, $graphViewerCoverageSnapshot);
