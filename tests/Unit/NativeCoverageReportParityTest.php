<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\NativeCoverageReportParity;

test('native admission preserves complete final coverage and strict evidence', function (string $vendor, string $uncovered): void {
    $root = dirname(__DIR__, 2);
    $process = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.enabled=1', '-d', 'xdebug.mode=coverage', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'display_errors=stderr', $root . '/tests/Fixtures/native-coverage-parity.php', $vendor, $uncovered],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_replace(getenv(), ['XDEBUG_MODE' => 'coverage'])
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Cannot start native coverage parity process.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    expect($stderr)->toBe('')->and($exit)->toBe(0)->and($stdout)->toBeString();
    $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    $lock = json_decode((string) file_get_contents($root . ($vendor === 'tests' ? '/tests' : '') . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name')['phpunit/php-code-coverage'];
    expect($result['driver'])->toBe(extension_loaded('pcov') || extension_loaded('xdebug') ? 'native' : 'recorded-library-data')
        ->and($result['stack']['stack'])->toBe($vendor === 'tests' ? 'tests' : 'application')
        ->and($result['stack']['version'])->toBe($locked . '.0')->toStartWith('14.')
        ->and($result['parity'])->toBeTrue()
        ->and($result['rawFiles'])->toBe(1)
        ->and($result['finalFiles'])->toBe(3)
        ->and($result['filterFiles'])->toBe(3)
        ->and($result['uncovered'])->toBeTrue()
        ->and($result['controls'])->toBe(14)
        ->and($result['restored'])->toBeTrue()
        ->and($result['filteredRejected'])->toBeTrue();
})->with([
    'tests library with uncovered sources' => ['tests', 'included'],
    'tests library without child expansion' => ['tests', 'excluded'],
    'application library with uncovered sources' => ['include', 'included'],
    'application library without child expansion' => ['include', 'excluded'],
]);
