<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

use PHPUnit\Runner\CodeCoverage as CoverageRunner;
use SebastianBergmann\CodeCoverage\CodeCoverage;

/**
 * The graph viewer pages run in their own PHP process: a built-in web server or
 * a CLI child that serves the physical entry file. While the parent PHPUnit run
 * collects coverage, tests/Fixtures/graph-viewer-coverage.php is prepended to
 * every request of that process, and each report is admitted only with the
 * producer, scenario and source hashes registered here.
 */
final class GraphViewerCoverageRegistration
{
    public const PRODUCER = 'tests/Fixtures/graph-viewer-coverage.php';
    public const MARKERS = ['graph-viewer-request-completed'];
    /** Measured sources; temporary page copies are attributed to these only when byte-identical. */
    public const MEASURED = [
        'graph.php', 'graph_view.php', 'graph_xport.php', 'graph_image.php', 'graph_json.php',
        'lib/functions.php',
        'src/Graphing/Domain/GraphZoom.php',
        'src/Graphing/Infrastructure/Legacy/NativeGraphDetail.php',
        'src/Graphing/Infrastructure/Legacy/NativeGraphDisplay.php',
        'src/Platform/Contract/NativePageRequest.php',
        'src/Platform/Infrastructure/Legacy/NativePageForwarder.php',
        'lib/api_tree.php', 'lib/auth.php', 'lib/html_tree.php',
        'src/Graphing/Infrastructure/Legacy/GraphDisplayPage.php',
        'src/Graphing/Infrastructure/Legacy/GraphMediaRequest.php',
        'src/Graphing/Infrastructure/Legacy/NativeGraphMedia.php',
        'src/Graphing/Infrastructure/Legacy/GraphViewRequest.php',
        'src/Graphing/Infrastructure/Legacy/NativeGraphPageResponse.php',
        'src/Graphing/Infrastructure/Symfony/Controller/GraphDisplayController.php',
        'src/Graphing/Infrastructure/Symfony/Controller/GraphMediaController.php',
        'src/Graphing/Infrastructure/Symfony/Controller/GraphViewController.php',
        'src/Graphing/Infrastructure/Symfony/Security/NativeGraphAdmissionVoter.php',
        'src/Graphing/Infrastructure/Symfony/Security/NativeGraphAdmissionDenied.php',
    ];
    public const SOURCES = [
        ...self::MEASURED,
        'composer.lock', 'tests/composer.lock', self::PRODUCER,
        'tests/Symfony/GraphViewerCoverageRegistration.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
        'tests/Fixtures/rrd-process-coverage.php',
        'tests/Helpers/GraphZoomNativeHarness.php', 'tests/Fixtures/graph-zoom-native.php',
        'tests/Unit/GraphZoomNativeControllerTest.php', 'tests/Unit/GraphInvalidLocalGraphIdTest.php',
        'tests/Unit/GraphDisplayHttpTest.php', 'tests/Unit/Security/Auth/RealtimeButtonGateTest.php',
        'tests/Helpers/GraphXport.php', 'tests/Unit/Core/Rrd/RrdGraphCharacterizationTest.php',
        'tests/Unit/Core/Rrd/RrdObservedWindowTest.php', 'tests/Unit/Ghsa977wRegressionTest.php',
        'tests/Unit/Security/TitleAndExportOutputTest.php',
        'tests/Fixtures/graph-view-list-native.php', 'tests/Unit/GraphViewListNativeTest.php',
        'tests/Fixtures/graph-media-native.php', 'tests/Symfony/GraphMediaHttpTest.php',
        'tests/Fixtures/native-worker-runtime-config.php', 'tests/Symfony/NativeWorkerCandidate.php', 'tests/Symfony/GraphTreeViewerNativeTest.php',
    ];
    private const array FATAL = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    private static bool $rejectionsVerified = false;

    public static function active(): ?CodeCoverage
    {
        $runner = CoverageRunner::instance();

        return $runner->isActive() ? $runner->codeCoverage() : null;
    }

    /**
     * PHP options and environment that measure a child serving the scenario.
     *
     * @param array<string, string> $copies absolute copy path => measured source it must equal
     * @return array{list<string>, array<string, string>}
     */
    public static function child(string $directory, string $scenario, array $copies = [], bool $applicationStack = false): array
    {
        $root = dirname(__DIR__, 2);
        foreach ($copies as $source) {
            if (!in_array($source, self::MEASURED, true)) {
                throw new \InvalidArgumentException('Unregistered graph viewer copy: ' . $source);
            }
        }

        // Page copies live outside the checkout, so PCOV instruments the whole tree except dependencies and tests.
        return [
            // Preserve separate source locations for adjacent output statements in measured requests.
            [
                '-d', 'opcache.enable_cli=1', '-d', 'opcache.optimization_level=0',
                '-d', 'auto_prepend_file=' . $root . '/' . self::PRODUCER,
                '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~',
            ],
            [
                'GRAPH_VIEWER_COVERAGE_DIRECTORY' => $directory,
                'GRAPH_VIEWER_COVERAGE_SCENARIO' => $scenario,
                'GRAPH_VIEWER_COVERAGE_COPIES' => json_encode($copies, JSON_THROW_ON_ERROR),
                'GRAPH_VIEWER_COVERAGE_STACK' => $applicationStack ? 'application' : 'tests',
            ],
        ];
    }

    /** Child side: called by the prepended producer before tests/Fixtures/rrd-process-coverage.php starts measuring. */
    public static function configureChild(string $root): array
    {
        $directory = getenv('GRAPH_VIEWER_COVERAGE_DIRECTORY');
        $scenario = getenv('GRAPH_VIEWER_COVERAGE_SCENARIO');
        $copies = json_decode((string) getenv('GRAPH_VIEWER_COVERAGE_COPIES'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_string($directory) || !is_dir($directory) || !is_string($scenario) || $scenario === '' || !is_array($copies)) {
            throw new \RuntimeException('Missing graph viewer coverage fixture.');
        }
        $mapped = [];
        foreach ($copies as $copy => $source) {
            if (!in_array($source, self::MEASURED, true)) {
                throw new \RuntimeException('Unregistered graph viewer copy: ' . $source);
            }
            $mapped[$copy] = $root . '/' . $source;
        }
        define('GRAPH_VIEWER_TEST_COVERAGE', true);
        if (getenv('GRAPH_VIEWER_COVERAGE_STACK') === 'application') {
            define('GRAPH_VIEWER_APPLICATION_TEST_COVERAGE', true);
        }
        define('RRD_TEST_COVERAGE_DIRECTORY', $directory);
        if ($mapped !== []) {
            define('RRD_TEST_ADDITIONAL_COVERAGE_COPIES', $mapped);
        }

        return \NativeChildCoverageEvidence::snapshot($root, self::PRODUCER, $scenario, self::SOURCES);
    }

    /** Child side: a request that ended in a fatal error leaves its report without the completion marker. */
    public static function completed(): array
    {
        $error = error_get_last();

        return $error !== null && in_array($error['type'], self::FATAL, true) ? [] : self::MARKERS;
    }

    /**
     * Merges every report the child wrote for this scenario into the parent run.
     *
     * @param list<string> $hits sources at least one admitted request must have executed
     */
    public static function admit(CodeCoverage $coverage, string $directory, string $scenario, array $hits, int $requests): void
    {
        $root = dirname(__DIR__, 2);
        $reports = glob($directory . '/*.coverage');
        if ($reports === false || count($reports) !== $requests) {
            throw new \RuntimeException('Expected ' . $requests . ' graph viewer coverage reports.');
        }
        $executed = [];
        foreach ($reports as $report) {
            $measured = \NativeChildCoverageEvidence::load($report, $root, self::PRODUCER, $scenario, self::SOURCES, self::MARKERS, []);
            if (!self::$rejectionsVerified) {
                $count = \NativeChildCoverageEvidence::verifyRejections($report, $root, self::PRODUCER, $scenario, self::SOURCES, self::MARKERS, [], 'src/Graphing/Infrastructure/Legacy/NativeGraphDisplay.php');
                if ($count !== count(self::SOURCES) + count(self::MARKERS) + 10) {
                    throw new \RuntimeException('Graph viewer coverage rejection controls were incomplete.');
                }
                self::$rejectionsVerified = true;
            }
            foreach ($measured->getData(true)->lineCoverage() as $file => $lines) {
                if (array_filter($lines, static fn($tests): bool => is_array($tests) && $tests !== [])) {
                    $executed[$file] = true;
                }
            }
            $coverage->merge($measured);
            unlink($report . '.json');
            unlink($report);
        }
        foreach ($hits as $source) {
            if (!isset($executed[realpath($root . '/' . $source)])) {
                throw new \RuntimeException('Required graph viewer source was not executed: ' . $source);
            }
        }
    }
}
