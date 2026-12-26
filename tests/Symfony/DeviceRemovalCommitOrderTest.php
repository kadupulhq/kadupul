<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceRemovalCommitOrder;

use PDO;
use RuntimeException;

require_once __DIR__ . '/../Helpers/PhpSource.php';
$log = [];
$commits = [];
$primaryCommits = true;
function db_commit_transaction()
{
    $GLOBALS['commits'][] = 'primary';

    return $GLOBALS['primaryCommits'];
}
function cacti_log(string $message, bool $output = false, string $environ = '')
{
    $GLOBALS['log'][] = $environ . ': ' . $message;
}
// A fixed first-party function body; the worker itself needs a Cacti bootstrap.
eval('namespace ' . __NAMESPACE__ . '; use RuntimeException;' . \test_php_function_source(file_get_contents(__DIR__ . '/../../bin/legacy-device-remove.php'), 'device_removal_commit'));

// nosemgrep: php.lang.security.eval-use.eval-use

beforeEach(function (): void {
    $GLOBALS['log'] = [];
    $GLOBALS['commits'] = [];
    $GLOBALS['primaryCommits'] = true;
});

/** @return PDO A collector whose commit succeeds or fails, recording the order. */
function collector(int $pollerId, bool $succeeds): PDO
{
    $remote = test()->createMock(PDO::class);
    $remote->method('commit')->willReturnCallback(static function () use ($pollerId, $succeeds): bool {
        $GLOBALS['commits'][] = 'collector ' . $pollerId;

        return $succeeds;
    });

    return $remote;
}

test('the main database commits before any collector', function (): void {
    device_removal_commit([2 => collector(2, true), 3 => collector(3, true)], [7]);

    expect($GLOBALS['commits'])->toBe(['primary', 'collector 2', 'collector 3'])
        ->and($GLOBALS['log'])->toBe([]);
});

test('a failed primary commit leaves the collectors uncommitted', function (): void {
    $GLOBALS['primaryCommits'] = false;

    expect(fn() => device_removal_commit([2 => collector(2, true)], [7]))->toThrow(function (RuntimeException $error): void {
        expect($error->getMessage())->toBe('Commit failed');
    }, message: 'Expected the commit to be refused');

    // The collector must not have committed; the caller rolls it back.
    expect($GLOBALS['commits'])->toBe(['primary']);
});

test('a failed collector commit is logged against that collector', function (): void {
    device_removal_commit([2 => collector(2, false), 3 => collector(3, true)], [7, 8]);

    expect($GLOBALS['commits'])->toBe(['primary', 'collector 2', 'collector 3'])
        ->and($GLOBALS['log'])->toHaveCount(1)
        ->and($GLOBALS['log'][0])->toContain('collector 2 did not commit')
        ->toContain('Devices 7,8')
        ->toStartWith('AUDIT: ERROR');
});
