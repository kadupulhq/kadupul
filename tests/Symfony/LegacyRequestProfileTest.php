<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyRequestProfile;

use PHPUnit\Runner\CodeCoverage;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

// include/global.php needs a database, so the shutdown writer and the counter
// run as the shipped files in tests/Fixtures/legacy-request-profile-native.php.
// When PHPUnit collects coverage the child records its own and this test
// merges it, so both files are measured rather than only exercised.

const PRODUCER = 'tests/Fixtures/legacy-request-profile-native.php';
const SOURCES = ['tests/Helpers/NativeChildCoverageEvidence.php', 'lib/database.php', 'include/request_profile.php', 'src/Platform/Infrastructure/Profiling/RequestProfileLog.php'];
const MARKERS = ['legacy-profile-scenario-completed'];

beforeEach(function (): void {
    $this->directory = '';
    $this->rejectionsChecked = false;
    $this->directory = sys_get_temp_dir() . '/kadupul-legacy-profile-' . bin2hex(random_bytes(6));
    mkdir($this->directory);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory);
});

/**
 * @param array<string, string|false> $env false removes the variable from the child
 * @param list<string> $hits sources the scenario must execute
 */
function runLegacyScript(string $scenario, array $env, array $hits): void
{
    $root = dirname(__DIR__, 2);
    $coverage = CodeCoverage::instance()->isActive() ? CodeCoverage::instance()->codeCoverage() : null;
    $process = new Process(
        [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~',
            $root . '/' . PRODUCER, test()->directory, $scenario, $coverage !== null ? 'coverage' : ''],
        null,
        $env + ['KADUPUL_PROFILE_LOG' => test()->directory . '/requests.jsonl', 'HTTP_X_KADUPUL_PROFILE_ID' => 'legacy-1'],
    );
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('');

    if ($coverage === null) {
        return;
    }
    $report = test()->directory . '/' . $scenario . '.coverage';
    $child = \NativeChildCoverageEvidence::load($report, $root, PRODUCER, $scenario, SOURCES, MARKERS, $hits);
    if (!test()->rejectionsChecked && $scenario === 'counted') {
        expect(\NativeChildCoverageEvidence::verifyRejections($report, $root, PRODUCER, $scenario, SOURCES, MARKERS, $hits, 'src/Platform/Infrastructure/Profiling/RequestProfileLog.php'))->toBe(count(SOURCES) + count(MARKERS) + 10);
        test()->rejectionsChecked = true;
    }
    $coverage->merge($child);
    unlink($report . '.json');
    unlink($report);
}

/** @return list<array<string, mixed>> */
function records(): array
{
    $lines = file(test()->directory . '/requests.jsonl', FILE_IGNORE_NEW_LINES);
    expect($lines)->toBeArray();

    return array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
}

test('legacy shutdown writer records the legacy query count when profiling', function (): void {
    runLegacyScript('counted', ['KADUPUL_PROFILE' => '1'], ['lib/database.php', 'include/request_profile.php', 'src/Platform/Infrastructure/Profiling/RequestProfileLog.php']);

    $records = records();
    expect($records)->toHaveCount(1)
        ->and($records[0]['id'])->toBe('legacy-1')
        ->and($records[0]['queries'])->toBe(2)
        ->and($records[0]['ms'])->toBeFloat()
        ->and($records[0]['peak_bytes'])->toBeGreaterThan(0);
});

test('legacy writer records null when the counter is unavailable', function (): void {
    runLegacyScript('uncounted', ['KADUPUL_PROFILE' => '1'], ['include/request_profile.php', 'src/Platform/Infrastructure/Profiling/RequestProfileLog.php']);

    $records = records();
    expect($records)->toHaveCount(1);
    \PHPUnit\Framework\Assert::assertArrayHasKey('queries', $records[0]);
    expect($records[0]['queries'])->toBeNull();
});

test('legacy writer is inert when profiling is zero', function (): void {
    runLegacyScript('counted', ['KADUPUL_PROFILE' => '0'], ['include/request_profile.php']);

    expect($this->directory . '/requests.jsonl')->not->toBeFile();
});

test('legacy writer is inert when profiling is absent from the environment', function (): void {
    runLegacyScript('counted', ['KADUPUL_PROFILE' => false], ['include/request_profile.php']);

    expect($this->directory . '/requests.jsonl')->not->toBeFile();
});

test('legacy writer writes nothing without an id', function (): void {
    runLegacyScript('counted', ['KADUPUL_PROFILE' => '1', 'HTTP_X_KADUPUL_PROFILE_ID' => ''], ['include/request_profile.php']);

    expect($this->directory . '/requests.jsonl')->not->toBeFile();
});

test('every statement execution counts once at the single choke point', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/database.php');
    $body = test_php_function_source($source, 'db_execute_prepared');

    expect(substr_count($body, '$query->execute('))->toBe(2)
        ->and(substr_count($body, 'db_statement_count(true);'))->toBe(1)
        ->and(strpos($body, 'db_statement_count(true);'))->toBeLessThan(strpos($body, '$query->execute();'));
});
