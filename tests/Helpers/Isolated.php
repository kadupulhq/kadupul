<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Runner\CodeCoverage;
use PHPUnit\TextUI\Configuration\Registry;
use Symfony\Component\Process\Process;

/** True in the child process that isolated() starts for one test. */
function inIsolatedProcess(): bool
{
    return getenv('KADUPUL_ISOLATED_TEST') !== false;
}

/**
 * Runs the calling test's body in a PHP process of its own.
 *
 * A test needs this when it defines constants or functions, loads a legacy
 * file that does, or starts a session. The child runs the same test through
 * Pest, where this function calls the body directly.
 */
function isolated(\Closure $body): void
{
    $proxy = test();
    if (!$proxy instanceof \Pest\Support\HigherOrderTapProxy) {
        throw new \LogicException('No active Pest test');
    }
    $test = $proxy->target;
    if (!$test instanceof \Pest\Contracts\HasPrintableTestCaseName) {
        throw new \LogicException('Expected Pest on PHPUnit');
    }
    $name = $test->nameWithDataSet();
    if (getenv('KADUPUL_ISOLATED_TEST') === $name) {
        $expected = getenv('KADUPUL_ISOLATED_STACK');
        if ($expected !== false) {
            $descriptor = json_decode($expected, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($descriptor) || array_keys($descriptor) !== ['stack', 'version', 'class_sha256']) {
                throw new \UnexpectedValueException('Invalid parent stack');
            }
            NativeCoverageStack::verify(dirname(__DIR__, 2), [
                'stack' => $descriptor['stack'],
                'version' => $descriptor['version'],
                'class_sha256' => $descriptor['class_sha256'],
            ]);
        }
        $body();

        return;
    }
    // Pest adds the data set to the description when a test starts; its filter reads the name from before that.
    $title = $test->getPrintableTestCaseMethodName();
    $data = ' with ' . $test->dataName();
    $title = (str_ends_with($title, $data) ? substr($title, 0, -strlen($data)) : $title) . $test->dataSetAsString();
    $file = (new \ReflectionFunction($body))->getFileName();
    if ($file === false) {
        throw new \RuntimeException('The isolated test must be declared in a file.');
    }
    $report = tempnam(sys_get_temp_dir(), 'kadupul-isolated-');
    if ($report === false) {
        throw new \RuntimeException('Unable to allocate isolated test report');
    }
    $events = $report . '.events';
    $configuration = Registry::get();
    $coverage = CodeCoverage::instance();
    $stack = $coverage->isActive() ? NativeCoverageStack::capture(dirname(__DIR__, 2)) : null;
    $coverageFile = $report . '.cov';
    $flags = $stack === null ? ['--no-coverage'] : ['--coverage-php', $coverageFile];
    if ($coverage->isActive() && $configuration->pathCoverage()) {
        $flags[] = '--path-coverage';
    } elseif ($coverage->isActive() && $configuration->branchCoverage()) {
        $flags[] = '--branch-coverage';
    }
    // The child starts in tests/. In particular a relative pcov.directory
    // would silently measure a different tree there.
    $ini = [];
    if ($stack !== null && extension_loaded('pcov')) {
        $directory = (string) ini_get('pcov.directory');
        if ($directory !== '' && !str_starts_with($directory, DIRECTORY_SEPARATOR) && preg_match('/^[a-z]:/i', $directory) !== 1) {
            $directory = getcwd() . DIRECTORY_SEPARATOR . $directory;
        }
        $ini = ['-d', 'pcov.enabled=' . (int) ini_get('pcov.enabled'), '-d', 'pcov.directory=' . $directory,
            '-d', 'pcov.exclude=' . ini_get('pcov.exclude')];
    }
    if ($stack !== null && extension_loaded('xdebug')) {
        array_push($ini, '-d', 'xdebug.mode=' . ini_get('xdebug.mode'));
    }
    $settings = [
        ...($configuration->hasConfigurationFile() ? ['--configuration', $configuration->configurationFile()] : ['--no-configuration']),
        '--bootstrap', $configuration->hasBootstrap() ? $configuration->bootstrap() : 'autoload-application.php',
    ];
    $child = new Process(
        [PHP_BINARY, ...$ini, 'vendor/bin/pest', '--test-directory=.', ...$flags, '--colors=never', '--fail-on-empty-test-suite', '--fail-on-warning', '--fail-on-risky', '--fail-on-incomplete', '--fail-on-deprecation', ...$settings, '--filter', '/::' . preg_quote($title, '/') . '$/', '--log-junit', $report, '--log-events-text', $events, $file],
        dirname(__DIR__),
        ['KADUPUL_ISOLATED_TEST' => $name,
            'KADUPUL_ISOLATED_STACK' => $stack === null ? false : json_encode($stack, JSON_THROW_ON_ERROR),
            'PARATEST' => false, 'TEST_TOKEN' => false, 'UNIQUE_TEST_TOKEN' => false],
        timeout: 300,
    );
    try {
        $exit = $child->run();
        if (preg_match('/^\s*(?:INFO\s+)?(?:PHP )?(?:Warning|Notice|Deprecated|Fatal error):/im', $child->getErrorOutput() . "\n" . $child->getOutput()) === 1) {
            throw new \RuntimeException("The isolated test failed: PHP diagnostics\n" . $child->getOutput() . $child->getErrorOutput());
        }
        $xml = file_get_contents($report);
        $results = $xml === false || $xml === '' ? false : simplexml_load_string($xml);
        $cases = $results === false ? null : $results->xpath('//testcase');
        $case = $cases[0] ?? null;
        if ($exit !== 0 || $case === null || $cases === null || count($cases) !== 1) {
            $reason = $case === null ? "the child ended with code $exit and no result" : '';
            $message = "The isolated test failed: $reason\n" . $child->getOutput() . $child->getErrorOutput();
            if ($exit === 1 && $cases !== null && count($cases) === 1 && isset($case->failure) && !isset($case->error)) {
                $test::fail($message);
            }
            throw new \RuntimeException($message);
        }
        if (isset($case->skipped)) {
            // PHPUnit 13 writes an empty <skipped/> to JUnit. Its skip event
            // includes the prerequisite on the following line.
            $log = is_file($events) ? file_get_contents($events) : false;
            if ($log === false || preg_match('/^Test Skipped \([^\r\n]+\)\R([^\r\n]+)/m', $log, $match) !== 1
                || trim($match[1]) === '' || str_starts_with($match[1], 'After Test Method') || str_starts_with($match[1], 'Test Finished')) {
                throw new \RuntimeException('Missing isolated skip reason for ' . $name);
            }
            $test::markTestSkipped($match[1]);
        }
        if ($stack !== null) {
            NativeCoverageStack::verify(dirname(__DIR__, 2), $stack);
            if (!is_file($coverageFile) || filesize($coverageFile) === 0) {
                $test::fail('Missing isolated coverage for ' . $name);
            }
            $coverage->codeCoverage()->merge(SerializedCoverage::load($coverageFile));
        }
        $assertions = (int) $case['assertions'];
        if ($assertions < 0) {
            throw new \UnexpectedValueException('Negative assertion count');
        }
        $test->addToAssertionCount($assertions);
    } finally {
        unlink($report);
        if (is_file($events)) {
            unlink($events);
        }
        if (is_file($coverageFile)) {
            unlink($coverageFile);
        }
    }
}
